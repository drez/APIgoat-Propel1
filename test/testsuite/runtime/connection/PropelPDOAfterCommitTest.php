<?php

/**
 * This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * @license    MIT License
 */

// by path: the autoloader of the PHPUnit install may carry its own copy of Propel
require_once dirname(__FILE__) . '/../../../../runtime/lib/Propel.php';
require_once dirname(__FILE__) . '/../../../../runtime/lib/exception/PropelException.php';
require_once dirname(__FILE__) . '/../../../../runtime/lib/connection/PropelPDO.php';
require_once dirname(__FILE__) . '/../../../../runtime/lib/adapter/MSSQL/MssqlPropelPDO.php';

/**
 * Test for PropelPDO::afterCommit(). Runs on an in-memory SQLite database,
 * without the bookstore fixture.
 *
 * @package    runtime.connection
 */
class PropelPDOAfterCommitTest extends \PHPUnit\Framework\TestCase
{
    /** @var string[] */
    private $calls = array();

    private function createConnection($class = 'PropelPDO')
    {
        $con = new $class('sqlite::memory:');
        $con->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $con->exec('CREATE TABLE item (name TEXT)');

        return $con;
    }

    private function record($name)
    {
        return function () use ($name) {
            $this->calls[] = $name;
        };
    }

    private function countItems(PDO $con)
    {
        return (int) $con->query('SELECT COUNT(*) FROM item')->fetchColumn();
    }

    /** The callbacks still queued, where no behaviour shows it without also dropping them. */
    private function pending(PropelPDO $con)
    {
        $property = new ReflectionProperty('PropelPDO', 'afterCommitCallbacks');

        return $property->getValue($con);
    }

    public static function connectionClasses()
    {
        return array(array('PropelPDO'), array('MssqlPropelPDO'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('connectionClasses')]
    public function testRunsAtOnceOutsideATransaction($class)
    {
        $con = $this->createConnection($class);
        $con->afterCommit($this->record('a'));

        $this->assertSame(array('a'), $this->calls);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('connectionClasses')]
    public function testNestedCallbackRunsOnceAfterTheOuterCommit($class)
    {
        $con = $this->createConnection($class);
        $inTransaction = null;

        $con->beginTransaction();
        $con->beginTransaction();
        $con->exec("INSERT INTO item VALUES ('x')");
        $con->afterCommit(function () use ($con, &$inTransaction) {
            $inTransaction = $con->isInTransaction();
            $this->calls[] = 'a';
        });
        $con->commit();
        $this->assertSame(array(), $this->calls);
        $con->commit();

        $this->assertSame(array('a'), $this->calls);
        $this->assertFalse($inTransaction);
        $this->assertSame(1, $this->countItems($con));

        $con->beginTransaction();
        $con->commit();
        $this->assertSame(array('a'), $this->calls);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('connectionClasses')]
    public function testCallbacksKeepTheirOrder($class)
    {
        $con = $this->createConnection($class);

        $con->beginTransaction();
        $con->afterCommit($this->record('a'));
        $con->beginTransaction();
        $con->afterCommit($this->record('b'));
        $con->commit();
        $con->afterCommit($this->record('c'));
        $con->commit();

        $this->assertSame(array('a', 'b', 'c'), $this->calls);
    }

    public static function rollBackMethods()
    {
        $cases = array();
        foreach (self::connectionClasses() as $class) {
            $cases[] = array($class[0], 'rollBack');
            $cases[] = array($class[0], 'forceRollBack');
        }

        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rollBackMethods')]
    public function testRollBackDropsTheCallbacks($class, $method)
    {
        $con = $this->createConnection($class);

        $con->beginTransaction();
        $con->exec("INSERT INTO item VALUES ('x')");
        $con->afterCommit($this->record('dropped'));
        $con->$method();

        $this->assertSame(0, $this->countItems($con));

        $con->beginTransaction();
        $con->commit();
        $this->assertSame(array(), $this->calls);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('connectionClasses')]
    public function testForceRollBackFromANestedLevelDropsTheCallbacks($class)
    {
        $con = $this->createConnection($class);

        $con->beginTransaction();
        $con->beginTransaction();
        $con->exec("INSERT INTO item VALUES ('x')");
        $con->afterCommit($this->record('dropped'));
        $con->forceRollBack();

        $this->assertSame(0, $con->getNestedTransactionCount());
        $this->assertSame(0, $this->countItems($con));

        $con->beginTransaction();
        $con->commit();
        $this->assertSame(array(), $this->calls);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('connectionClasses')]
    public function testCommitRefusedAfterAnInnerRollBackDropsTheCallbacks($class)
    {
        $con = $this->createConnection($class);

        $con->beginTransaction();
        $con->exec("INSERT INTO item VALUES ('x')");
        $con->afterCommit($this->record('dropped'));
        $con->beginTransaction();
        $con->rollBack();
        $this->assertSame(array(), $this->calls);

        try {
            $con->commit();
            $this->fail('The commit should have been refused');
        } catch (PropelException $e) {
            $this->assertStringContainsString('nested transaction', $e->getMessage());
        }

        $this->assertSame(array(), $this->pending($con));
        if ($class === 'MssqlPropelPDO') {
            // no abort on a refused commit here: the caller rolls back
            $this->assertSame(1, $con->getNestedTransactionCount());
            $con->rollBack();
        }

        $this->assertSame(0, $con->getNestedTransactionCount());
        $this->assertSame(0, $this->countItems($con));

        $con->beginTransaction();
        $con->commit();
        $this->assertSame(array(), $this->calls);
    }

    public static function mssqlRollBackMethods()
    {
        return array(array('rollBack'), array('forceRollBack'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mssqlRollBackMethods')]
    public function testMssqlRollBackStatementThatThrowsStillDropsTheCallbacks($method)
    {
        $con = $this->createConnection('MssqlPropelPDO');

        $con->beginTransaction();
        $con->afterCommit($this->record('dropped'));
        // ends the transaction behind the back of the connection: ROLLBACK will fail
        $con->exec('COMMIT');

        try {
            $con->$method();
            $this->fail('The rollback statement should have thrown');
        } catch (PDOException $e) {
        }

        $this->assertSame(array(), $this->pending($con));
    }

    public function testMssqlCommitStatementThatFailsSilentlyDropsTheCallbacks()
    {
        $con = $this->createConnection('MssqlPropelPDO');
        $con->exec('PRAGMA foreign_keys = ON');
        $con->exec('CREATE TABLE parent (id INTEGER PRIMARY KEY)');
        $con->exec('CREATE TABLE child (parent_id INTEGER REFERENCES parent (id) DEFERRABLE INITIALLY DEFERRED)');
        $con->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

        $con->beginTransaction();
        $con->exec('INSERT INTO child VALUES (1)');
        $con->afterCommit($this->record('dropped'));

        $this->assertFalse($con->commit());
        $this->assertSame(0, $con->getNestedTransactionCount());
        $this->assertSame(array(), $this->pending($con));
        $this->assertSame(array(), $this->calls);
    }

    public static function errorModes()
    {
        return array(
            'commit returns false' => array(PDO::ERRMODE_SILENT),
            'commit throws' => array(PDO::ERRMODE_EXCEPTION),
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('errorModes')]
    public function testFailedDriverCommitDropsTheCallbacks($errorMode)
    {
        $con = $this->createConnection();
        $con->exec('PRAGMA foreign_keys = ON');
        $con->exec('CREATE TABLE parent (id INTEGER PRIMARY KEY)');
        $con->exec('CREATE TABLE child (parent_id INTEGER REFERENCES parent (id) DEFERRABLE INITIALLY DEFERRED)');
        $con->setAttribute(PDO::ATTR_ERRMODE, $errorMode);

        $con->beginTransaction();
        $con->exec('INSERT INTO child VALUES (1)');
        $con->afterCommit($this->record('dropped'));

        try {
            $this->assertFalse($con->commit());
        } catch (PDOException $e) {
            $this->assertSame(PDO::ERRMODE_EXCEPTION, $errorMode);
        }

        $this->assertFalse($con->isInTransaction());

        $con->beginTransaction();
        $con->commit();
        $this->assertSame(array(), $this->calls);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('connectionClasses')]
    public function testCallbackMayOpenATransactionAndRegisterAnother($class)
    {
        $con = $this->createConnection($class);

        $con->beginTransaction();
        $con->afterCommit(function () use ($con) {
            $con->beginTransaction();
            $con->exec("INSERT INTO item VALUES ('y')");
            $con->afterCommit($this->record('inner'));
            $this->calls[] = 'before inner commit';
            $con->commit();
            $con->afterCommit($this->record('at once'));
            $this->calls[] = 'end of first';
        });
        $con->afterCommit($this->record('second'));
        $con->commit();

        $this->assertSame(array('before inner commit', 'inner', 'at once', 'end of first', 'second'), $this->calls);
        $this->assertSame(1, $this->countItems($con));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('connectionClasses')]
    public function testThrowingCallbackDoesNotStopTheNextOnes($class)
    {
        $con = $this->createConnection($class);
        $first = new RuntimeException('first');

        $con->beginTransaction();
        $con->exec("INSERT INTO item VALUES ('x')");
        $con->afterCommit(function () use ($first) {
            throw $first;
        });
        $con->afterCommit($this->record('a'));
        $second = null;
        $con->afterCommit(function () use (&$second) {
            throw $second = new Error('secret row value');
        });
        $con->afterCommit($this->record('b'));
        $log = tempnam(sys_get_temp_dir(), 'aftercommit');
        $previousLog = ini_set('error_log', $log);

        try {
            $con->commit();
            $this->fail('The first exception should have been rethrown');
        } catch (RuntimeException $e) {
            $this->assertSame($first, $e);
        } finally {
            ini_set('error_log', $previousLog);
            $logged = file_get_contents($log);
            unlink($log);
        }

        $this->assertStringContainsString('Error in ' . __FILE__ . ':' . $second->getLine(), $logged);
        $this->assertStringNotContainsString('secret row value', $logged);
        $this->assertStringNotContainsString('RuntimeException', $logged);
        $this->assertSame(array('a', 'b'), $this->calls);
        $this->assertFalse($con->isInTransaction());
        // the usual catch { $con->rollBack(); } of the caller changes nothing
        $con->rollBack();
        $this->assertSame(1, $this->countItems($con));

        $con->beginTransaction();
        $con->commit();
        $this->assertSame(array('a', 'b'), $this->calls);
    }

    private function assertLeakWasRolledBack(PropelPDO $con)
    {
        $this->assertSame(array('next'), $this->calls);
        $this->assertSame(0, $con->getNestedTransactionCount());
        // the usual catch { $con->rollBack(); } of the caller changes nothing
        $con->rollBack();
        $rows = $con->query('SELECT name FROM item ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(array('next', 'x'), $rows);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('connectionClasses')]
    public function testCallbackThatThrowsInsideItsTransactionIsRolledBack($class)
    {
        $con = $this->createConnection($class);
        $failure = new RuntimeException('leak');

        $con->beginTransaction();
        $con->exec("INSERT INTO item VALUES ('x')");
        $con->afterCommit(function () use ($con, $failure) {
            $con->beginTransaction();
            $con->exec("INSERT INTO item VALUES ('leaked')");
            $con->afterCommit($this->record('registered in the leak'));
            throw $failure;
        });
        $con->afterCommit(function () use ($con) {
            $con->beginTransaction();
            $con->exec("INSERT INTO item VALUES ('next')");
            $con->commit();
            $this->calls[] = 'next';
        });

        try {
            $con->commit();
            $this->fail('The exception should have been rethrown');
        } catch (RuntimeException $e) {
            $this->assertSame($failure, $e);
        }

        $this->assertLeakWasRolledBack($con);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('connectionClasses')]
    public function testCallbackThatLeavesATransactionOpenIsRolledBackAndReported($class)
    {
        $con = $this->createConnection($class);

        $con->beginTransaction();
        $con->exec("INSERT INTO item VALUES ('x')");
        $con->afterCommit(function () use ($con) {
            $con->beginTransaction();
            $con->exec("INSERT INTO item VALUES ('leaked')");
            $con->afterCommit($this->record('registered in the leak'));
        });
        $con->afterCommit(function () use ($con) {
            $con->beginTransaction();
            $con->exec("INSERT INTO item VALUES ('next')");
            $con->commit();
            $this->calls[] = 'next';
        });

        try {
            $con->commit();
            $this->fail('The open transaction should have been reported');
        } catch (PropelException $e) {
            $this->assertStringContainsString('left a transaction open', $e->getMessage());
        }

        $this->assertLeakWasRolledBack($con);
    }
}
