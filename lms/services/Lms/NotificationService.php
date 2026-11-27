<?php
/**
 * NotificationService — hệ thống notification trong LMS.
 *
 * In-app notifications are stored in db_lms_notifications; password-reset email
 * is handled separately by MailService (SYS-03).
 *
 * PHP 7.3 compatible.
 */

namespace Lms;

class NotificationService extends LmsService
{
    /** @var int Kích thước batch mỗi lệnh INSERT trong notifyMany */
    protected $batchChunkSize = 500;
    /**
     * Tạo 1 thông báo cho 1 user.
     *
     * @param int    $userId
     * @param string $type    'tick_warning' | 'request_approved' | 'request_rejected'
     *                        | 'session_reminder' | 'payment_received' | 'system'
     * @param string $title
     * @param string $message
     * @param string $linkUrl
     * @return int|null notification id
     */
    public function notify($userId, $type, $title, $message = '', $linkUrl = '')
    {
        $this->clearErrors();
        $userId = (int) $userId;
        if ($userId <= 0) {
            $this->addError('user_id', 'User không hợp lệ.');
            return null;
        }

        $ok = $this->db->insert('db_lms_notifications', array(
            'user_id'  => $userId,
            'type'     => (string) $type,
            'title'    => (string) $title,
            'message'  => (string) $message,
            'link_url' => (string) $linkUrl,
            'is_read'  => 0,
        ));
        return $ok ? (int) $this->db->insertId : null;
    }

    /**
     * Thông báo cho nhiều user (VD: cả lớp).
     *
     * @param array  $userIds
     * @param string $type
     * @param string $title
     * @param string $message
     * @param string $linkUrl
     * @return int số thông báo đã tạo
     */
    public function notifyMany(array $userIds, $type, $title, $message = '', $linkUrl = '')
    {
        $cleanIds = array();
        foreach ($userIds as $uid) {
            $uid = (int) $uid;
            if ($uid > 0) {
                $cleanIds[$uid] = $uid;
            }
        }
        if (empty($cleanIds)) {
            return 0;
        }

        $type    = (string) $type;
        $title   = (string) $title;
        $message = (string) $message;
        $linkUrl = (string) $linkUrl;
        $count   = 0;

        $chunkSize = max(1, (int) $this->batchChunkSize);
        $ownsTx = !$this->db->inTransaction();
        if ($ownsTx) {
            $this->db->beginTransaction();
        }

        try {
            foreach (array_chunk(array_values($cleanIds), $chunkSize) as $chunk) {
                $valueSql = implode(',', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, 0)'));
                $params   = array();
                foreach ($chunk as $uid) {
                    array_push($params, $uid, $type, $title, $message, $linkUrl);
                }
                $ok = $this->db->safeExec(
                    'insert into `db_lms_notifications` (`user_id`, `type`, `title`, `message`, `link_url`, `is_read`) values ' . $valueSql,
                    $params
                );
                if ($ok === false) {
                    throw new \RuntimeException('Không thể tạo batch notification.');
                }
                $affected = $this->db->affectedRows();
                $count += $affected > 0 ? $affected : count($chunk);
            }

            if ($ownsTx) {
                $this->db->commit();
            }
            return $count;
        } catch (\Throwable $e) {
            if ($ownsTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log('[LMS notification] notifyMany failed: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Đánh dấu đã đọc.
     *
     * @param int      $notificationId
     * @param int|null $userId verify chủ sở hữu
     * @return bool
     */
    public function markRead($notificationId, $userId = null)
    {
        $notificationId = (int) $notificationId;
        if ($notificationId <= 0) {
            return false;
        }

        $params = array($notificationId);
        $where = 'id = ?';
        if ($userId !== null) {
            $userId = (int) $userId;
            if ($userId <= 0) {
                return false;
            }
            $where .= ' and user_id = ?';
            $params[] = $userId;
        }

        $exists = $this->db->safeFetchOne(
            'select id from db_lms_notifications where ' . $where . ' limit 1',
            $params
        );
        if (empty($exists)) {
            return false;
        }

        return (bool) $this->db->update(
            'db_lms_notifications',
            array('is_read' => 1, 'read_at' => $this->now()),
            $where,
            $params
        );
    }

    /**
     * Đánh dấu tất cả thông báo của 1 user là đã đọc.
     *
     * @param int $userId
     * @return bool
     */
    public function markAllRead($userId)
    {
        $this->clearErrors();
        $userId = (int) $userId;
        if ($userId <= 0) {
            $this->addError('user_id', 'User không hợp lệ.');
            return false;
        }

        return $this->db->update(
            'db_lms_notifications',
            array('is_read' => 1, 'read_at' => $this->now()),
            'user_id = ? and is_read = 0',
            array($userId)
        );
    }

    /**
     * Số thông báo chưa đọc (cho badge chuông).
     *
     * @param int $userId
     * @return int
     */
    public function unreadCount($userId)
    {
        return $this->db->count(
            'db_lms_notifications',
            'user_id = ? and is_read = 0',
            array((int) $userId)
        );
    }

    /**
     * Danh sách thông báo (mới trước).
     *
     * @param int $userId
     * @param int $limit
     * @return array
     */
    public function listForUser($userId, $limit = 20)
    {
        return $this->db->safeFetch(
            'select * from db_lms_notifications where user_id = ? order by created_at desc, id desc limit ' . (int) $limit,
            array((int) $userId)
        );
    }
}
