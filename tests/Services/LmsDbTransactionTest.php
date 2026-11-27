<?php
namespace Tests\Services;

use Tests\LmsTestCase;

/**
 * Tests cho transaction lồng nhau của LmsDb (nested depth counter + rollback-only).
 */
class LmsDbTransactionTest extends LmsTestCase
{
    private function programCount($name)
    {
        return (int) $this->db->count('db_lms_programs', 'name = ?', array($name));
    }

    public function testFlatTransactionCommitPersists()
    {
        $this->db->beginTransaction();
        $this->db->insert('db_lms_programs', array('name' => 'tx-flat'));
        $this->db->commit();

        $this->assertSame(0, $this->db->transactionDepth());
        $this->assertSame(1, $this->programCount('tx-flat'));
    }

    public function testInnerCommitDoesNotCommitOuterTransaction()
    {
        $this->db->beginTransaction();
        $this->db->insert('db_lms_programs', array('name' => 'tx-outer'));
        $this->db->beginTransaction();
        $this->db->insert('db_lms_programs', array('name' => 'tx-inner'));
        $this->db->commit();
        $this->assertSame(1, $this->db->transactionDepth());

        $this->db->rollBack();

        $this->assertSame(0, $this->db->transactionDepth());
        $this->assertSame(0, $this->programCount('tx-outer'));
        $this->assertSame(0, $this->programCount('tx-inner'));
    }

    public function testInnerRollbackPoisonsOuterCommit()
    {
        $this->db->beginTransaction();
        $this->db->insert('db_lms_programs', array('name' => 'tx-a'));
        $this->db->beginTransaction();
        $this->db->insert('db_lms_programs', array('name' => 'tx-b'));
        $this->db->rollBack();

        $thrown = false;
        try {
            $this->db->commit();
        } catch (\RuntimeException $e) {
            $thrown = true;
        }

        $this->assertTrue($thrown, 'Outer commit phải ném lỗi khi bước con đã rollback.');
        $this->assertSame(0, $this->db->transactionDepth());
        $this->assertSame(0, $this->programCount('tx-a'));
        $this->assertSame(0, $this->programCount('tx-b'));

        // Sau sự cố, transaction mới hoạt động bình thường
        $this->db->beginTransaction();
        $this->db->insert('db_lms_programs', array('name' => 'tx-after'));
        $this->db->commit();
        $this->assertSame(1, $this->programCount('tx-after'));
    }

    public function testCommitWithoutBeginIsHarmless()
    {
        $this->db->commit();
        $this->db->rollBack();
        $this->assertSame(0, $this->db->transactionDepth());
    }

    public function testInTransactionReflectsState()
    {
        $this->assertFalse($this->db->inTransaction());
        $this->db->beginTransaction();
        $this->assertTrue($this->db->inTransaction());
        $this->db->commit();
        $this->assertFalse($this->db->inTransaction());
    }
}
