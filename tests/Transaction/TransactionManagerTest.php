<?php

use PHPUnit\Framework\TestCase;
use Orm\Transaction\TransactionManager;

class TransactionManagerTest extends TestCase
{
    public function testBeginCommit()
    {
        $pdo = new PDO('sqlite::memory:');
        $trans = new TransactionManager($pdo);
        $result = $trans->beginTransaction();
        $this->assertTrue($result);
        $commit = $trans->commitTransaction();
        $this->assertTrue($commit);
    }

    public function testRunExecutesCallableAndCommits()
    {
        $pdo = new PDO('sqlite::memory:');
        $trans = new TransactionManager($pdo);
        $result = $trans->run(fn($pdo)=>42);
        $this->assertEquals(42, $result);
    }

    public function testRunRollsBackOnException()
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, val TEXT)');
        $trans = new TransactionManager($pdo);

        try {
            $trans->run(function ($pdo) {
                $pdo->exec("INSERT INTO t (val) VALUES ('rolled-back')");
                throw new Exception('Fail!');
            });
            $this->fail('Expected exception was not thrown.');
        } catch (Exception $e) {
            $this->assertSame('Fail!', $e->getMessage());
        }

        $count = $pdo->query('SELECT COUNT(*) FROM t')->fetchColumn();
        $this->assertSame(0, (int)$count);
    }

    public function testRunDoesNotTouchExistingTransaction()
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, val TEXT)');
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO t (val) VALUES ('outer')");
        $trans = new TransactionManager($pdo);

        try {
            $trans->run(fn($pdo) => $pdo->exec("INSERT INTO t (val) VALUES ('inner')"));
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('already active', $e->getMessage());
        }

        $this->assertTrue($pdo->inTransaction());
        $pdo->commit();

        $values = $pdo->query('SELECT val FROM t ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['outer'], $values);
    }

    public function testRunPreservesOriginalExceptionWhenCallbackClosesTransaction()
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $trans = new TransactionManager($pdo);

        try {
            $trans->run(function ($pdo) {
                $pdo->rollBack();
                throw new Exception('original failure');
            });
            $this->fail('Expected Exception was not thrown.');
        } catch (Exception $e) {
            $this->assertSame('original failure', $e->getMessage());
        }
    }
}