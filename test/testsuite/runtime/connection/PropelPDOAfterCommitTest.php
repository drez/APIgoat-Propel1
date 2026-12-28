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

    public function testForceRollBackFromANestedLevelDropsTheCallbacks()
    {
        $con = $this->createConnection();

        $con->beginTransaction();
        $con->beginTransaction();
        $con->afterCommit($this->record('dropped'));
        $con->forceRollBack();

        $con->beginTransaction();
        $con->commit();
        $this->assertSame(array(), $this->calls);
    }

    public function testCommitRefusedAfterAnInnerRollBackDropsTheCallbacks()
    {
        $con = $this->createConnection();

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

        $this->assertSame(0, $this->countItems($con));

        $con->beginTransaction();
        $con->commit();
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
        $con->afterCommit(function () {
            throw new Error('second');
        });
        $con->afterCommit($this->record('b'));

        try {
            $con->commit();
            $this->fail('The first exception should have been rethrown');
        } catch (RuntimeException $e) {
            $this->assertSame($first, $e);
        }

        $this->assertSame(array('a', 'b'), $this->calls);
        $this->assertFalse($con->isInTransaction());
        // the usual catch { $con->rollBack(); } of the caller changes nothing
        $con->rollBack();
        $this->assertSame(1, $this->countItems($con));

        $con->beginTransaction();
        $con->commit();
        $this->assertSame(array('a', 'b'), $this->calls);
    }
}
