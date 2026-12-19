<?php
namespace Orm\Transaction;

use PDO;
use RuntimeException;
use Throwable;

class TransactionManager
{
    public function __construct(private PDO $pdo) {}

    /**
     * Startet eine neue Transaktion.
     *
     * @return bool Gibt true zurück, wenn die Transaktion erfolgreich gestartet wurde, andernfalls false.
     */
    public function beginTransaction(): bool
    {
        return $this->pdo->beginTransaction();
    }

    /**
     * Commitet die aktuelle Transaktion.
     *
     * @return bool Gibt true zurück, wenn der Commit erfolgreich war, andernfalls false.
     */
    public function commitTransaction(): bool
    {
        return $this->pdo->commit();
    }

    /**
     * Runs the callback inside a transaction managed by this method.
     * The callback must not start or finish the transaction itself.
     */
    public function run(callable $callback): mixed
    {
        if ($this->pdo->inTransaction()) {
            throw new RuntimeException('Cannot start a transaction: a transaction is already active.');
        }

        if (!$this->pdo->beginTransaction()) {
            throw new RuntimeException('Failed to start transaction.');
        }

        try {
            $result = $callback($this->pdo);
            if ($this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
