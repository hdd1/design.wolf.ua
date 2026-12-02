<?php

use Design\DesignerException;
use Design\Notify;
use Design\OfferStatus;
use Design\OrderStatus;
use Design\Products;
use Design\Sql;

/**
 * Справжні гроші на dev для тестів купівлі (PurchasesTest, етап 5) і оплати карткою (CardPaymentsTest, етап 6): клієнт
 * DESIGN_TEST_CUSTOMER_ID (29), дизайнер DESIGN_TEST_DESIGNER_ID (25). moneySetUp() знімає їхні колонки customers, тест ставить
 * потрібні inv_sum / credit / overdraft_*, а moneyTearDown() (і завершення процесу при фатальній помилці) повертає все як було,
 * видаляє свої рядки transaction (id > max до тесту, paymethod '[design]%' — оплата, гонорар, поповнення карткою) і свої
 * design_* (замовлення, пропозиції, макети, листування, покупки, платежі карткою)
 */
trait MoneyFixture
{
    /** @var list<string> колонки customers, які тест змінює і повертає */
    private static array $moneyCols = ['inv_sum', 'credit', 'credit_ra', 'temp_credit_ra', 'parent_id', 'overdraft_start', 'overdraft_days'];

    private int $client;
    private int $designer;
    /** @var array<int, array> рядки customers до тесту */
    private array $saved = [];
    private int $maxTransaction = 0;
    /** @var list<int> */
    private array $orders = [];
    /** @var resource|null паралельний процес (тести одночасних купівель / підтверджень) */
    private $child = null;

    private function moneySetUp(): void
    {
        $this->client = (int)getenv('DESIGN_TEST_CUSTOMER_ID');
        $this->designer = (int)getenv('DESIGN_TEST_DESIGNER_ID');
        if ($this->client <= 0 || $this->designer <= 0) self::markTestSkipped('DESIGN_TEST_CUSTOMER_ID / DESIGN_TEST_DESIGNER_ID не задані');
        Notify::$sent = [];
        $this->maxTransaction = (int)Sql::value('SELECT COALESCE(MAX(id), 0) FROM transaction');
        foreach ([$this->client, $this->designer] as $id) {
            $row = Sql::one('SELECT ' . implode(', ', self::$moneyCols) . ' FROM customers WHERE id = ?', [$id]);
            if ($row === null) self::markTestSkipped("Клієнта $id немає в customers");
            $this->saved[$id] = $row;
        }
        // Фатальна помилка PHP не дійде до tearDown — гроші 29/25 повертає ще й завершення процесу (після tearDown — нічого не робить)
        register_shutdown_function(function (): void {
            if (!$this->saved) return;
            foreach ($this->moneySteps() as $step) {
                try {
                    $step();
                } catch (\Throwable) {
                }
            }
            $this->saved = [];
        });
    }

    /**
     * Повернення грошей: зупинити паралельний процес (інакше він купить, щойно звільниться замок), відкотити відкриту транзакцію,
     * повернути колонки customers, видалити свої рядки transaction. Для tearDown і для завершення процесу
     * @return list<\Closure(): void>
     */
    private function moneySteps(): array
    {
        return [
            function (): void {
                if (is_resource($this->child)) {
                    proc_terminate($this->child);
                    proc_close($this->child);
                }
                $this->child = null;
            },
            static function (): void {
                if (Sql::pdo()->inTransaction()) Sql::pdo()->rollBack();
            },
            function (): void {
                foreach ($this->saved as $id => $row) {
                    Sql::exec('UPDATE customers SET ' . implode(', ', array_map(static fn($c) => "$c = ?", self::$moneyCols)) . ' WHERE id = ?',
                        [...array_values($row), $id]);
                }
            },
            function (): void {
                if ($this->saved) {
                    Sql::exec("DELETE FROM transaction WHERE id > ? AND paymethod LIKE '[design]%' AND customer_id IN (?, ?)",
                        [$this->maxTransaction, $this->client, $this->designer]);
                }
            },
        ];
    }

    /**
     * Прибирання для tearDown: гроші, свої design_*, потім $extra (скинути хуки, env…). Кожен крок — окремо: збій одного (напр.
     * класу ще немає) не лишає гроші 29/25 зміненими; перша помилка — наприкінці
     * @param list<\Closure(): void> $extra
     */
    private function moneyTearDown(array $extra = []): void
    {
        $steps = [
            ...$this->moneySteps(),
            function (): void {
                if (!$this->orders) return;
                $in = implode(',', array_map('intval', $this->orders));
                Sql::exec("DELETE FROM design_wfp_payments WHERE order_id IN ($in)");
                Sql::exec("DELETE FROM design_purchases WHERE order_id IN ($in)");
                Sql::exec("DELETE FROM design_files WHERE order_id IN ($in)");
                Sql::exec("DELETE m FROM design_messages m JOIN design_offers f ON f.id = m.offer_id WHERE f.order_id IN ($in)");
                Sql::exec("DELETE FROM design_offers WHERE order_id IN ($in)");
                Sql::exec("DELETE FROM design_orders WHERE id IN ($in)");
            },
            ...$extra,
        ];
        $error = null;
        foreach ($steps as $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                $error ??= $e;
            }
        }
        $this->orders = [];
        $this->saved = [];
        Notify::$sent = [];
        if ($error !== null) throw $error;
    }

    /** Гроші клієнта/дизайнера на час тесту */
    private function money(int $id, int|float $invSum, int $credit = 0, array $extra = []): void
    {
        $set = ['inv_sum' => $invSum, 'credit' => $credit, 'credit_ra' => 0, 'temp_credit_ra' => 0, 'parent_id' => 0,
                'overdraft_start' => null, 'overdraft_days' => null];
        $set = array_merge($set, $extra);
        Sql::exec('UPDATE customers SET ' . implode(', ', array_map(static fn($c) => "$c = ?", array_keys($set))) . ' WHERE id = ?',
            [...array_values($set), $id]);
    }

    /**
     * Замовлення клієнта з обраною пропозицією дизайнера (D, P, k), $layouts нових активних макетів
     * @return array{0:int, 1:int} [orderId, offerId]
     */
    private function order(int $p = 800, int $d = 640, int $layouts = 1, int $status = OrderStatus::IN_WORK, array $orderExtra = []): array
    {
        $orderId = Sql::insert('design_orders', [
            'customer_id' => $this->client,
            'product_id' => Products::visible()[0]['id'],
            'status' => $status,
            'title' => 'Тест купівлі',
            'answers' => '[]',
        ] + $orderExtra);
        $this->orders[] = $orderId;
        $offerId = Sql::insert('design_offers', [
            'order_id' => $orderId, 'designer_id' => $this->designer, 'status' => OfferStatus::CHOSEN,
            'text' => 'Зроблю', 'price_designer' => $d, 'markup_percent' => 25, 'price_client' => $p, 'deadline' => date('Y-m-d'),
        ]);
        Sql::exec('UPDATE design_orders SET chosen_offer_id = ?, chosen_at = NOW() WHERE id = ?', [$offerId, $orderId]);
        for ($i = 1; $i <= $layouts; $i++) $this->layout($orderId, "Макет $i");
        return [$orderId, $offerId];
    }

    private function layout(int $orderId, string $label, int $status = 1, ?int $purchaseId = null): int
    {
        return Sql::insert('design_files', [
            'order_id' => $orderId, 'label' => $label, 'original_name' => "$label.pdf", 'file' => bin2hex(random_bytes(4)) . '.pdf',
            'size' => 1000, 'md5' => md5($label), 'status' => $status, 'purchase_id' => $purchaseId,
        ]);
    }

    private function balance(int $id): array
    {
        $r = Sql::one('SELECT inv_sum, credit, overdraft_start, overdraft_days FROM customers WHERE id = ?', [$id]);
        return ['inv_sum' => (int)round((float)$r['inv_sum']), 'credit' => (int)$r['credit'],
                'overdraft_start' => $r['overdraft_start'], 'overdraft_days' => $r['overdraft_days'] === null ? null : (int)$r['overdraft_days']];
    }

    /** @return list<array> рядки transaction цього тесту */
    private function transactions(): array
    {
        return Sql::all("SELECT * FROM transaction WHERE id > ? AND paymethod LIKE '[design]%' AND customer_id IN (?, ?) ORDER BY id",
            [$this->maxTransaction, $this->client, $this->designer]);
    }

    private function purchases(int $orderId): array
    {
        return Sql::all('SELECT * FROM design_purchases WHERE order_id = ? ORDER BY id', [$orderId]);
    }

    private function assertRefused(callable $fn, string $msg): void
    {
        try {
            $fn();
            $this->fail('очікувалась відмова: ' . $msg);
        } catch (DesignerException $e) {
            $this->assertSame($msg, $e->getMessage());
        }
    }
}
