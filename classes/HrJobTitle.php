<?php
/**
 * HrJobTitle — ناونیشانەکانی کار (hr_job_titles): the ready list a contract's
 * post is picked from (hr/contract-edit.php) and the contracts are filtered by
 * (hr/contracts.php), kept on hr/job-titles.php.
 *
 * A contract carries both the title picked (job_title_id) and its own copy of
 * the words (position): renaming one here changes what new contracts say, and
 * nothing already written. A title some contract uses is switched off, never
 * deleted.
 */

require_once __DIR__ . '/Database.php';

class HrJobTitle
{
    public const MAX = 150;

    private Database $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    /** Every title with how many contracts carry it (`used`): the active ones first, in their order. */
    public function all(): array
    {
        return $this->db->fetchAll(
            "SELECT t.*, (SELECT COUNT(*) FROM hr_contracts c WHERE c.job_title_id = t.id) AS used
             FROM hr_job_titles t ORDER BY t.is_active DESC, t.sort_order, t.title"
        );
    }

    /** The names to pick from. */
    public function names(): array
    {
        return array_column($this->db->fetchAll(
            "SELECT title FROM hr_job_titles WHERE is_active = 1 ORDER BY sort_order, title"
        ), 'title');
    }

    public function get(int $id): ?array
    {
        return $this->db->fetch("SELECT * FROM hr_job_titles WHERE id = ?", [$id]) ?: null;
    }

    /** The title written exactly so, active or not; null when it is not on the list. */
    public function idOf(string $title): ?int
    {
        $title = self::clean($title);
        $row = $title === '' ? null : $this->db->fetch("SELECT id FROM hr_job_titles WHERE title = ?", [$title]);
        return $row ? (int)$row['id'] : null;
    }

    /** Add a title ($id null) or rename one; returns its id. */
    public function save(?int $id, string $title): int
    {
        $title = self::clean($title);
        if ($title === '') {
            throw new InvalidArgumentException('ناونیشانی کار بنووسە');
        }
        $same = $this->idOf($title);
        if ($same !== null && $same !== $id) {
            throw new InvalidArgumentException('ناونیشانی «' . $title . '» پێشتر لە لیستەکەدا هەیە');
        }
        if ($id === null) {
            return (int)$this->db->insert('hr_job_titles', ['title' => $title]);
        }
        $this->mustExist($id);
        $this->db->update('hr_job_titles', ['title' => $title], 'id = :id', ['id' => $id]);
        return $id;
    }

    /** Off: not offered for new contracts; the ones that carry it keep it. */
    public function setActive(int $id, bool $active): void
    {
        $this->mustExist($id);
        $this->db->update('hr_job_titles', ['is_active' => $active ? 1 : 0], 'id = :id', ['id' => $id]);
    }

    /** Only one no contract uses. */
    public function delete(int $id): void
    {
        $this->mustExist($id);
        if ((int)$this->db->fetch("SELECT COUNT(*) AS n FROM hr_contracts WHERE job_title_id = ?", [$id])['n'] > 0) {
            throw new InvalidArgumentException('ئەم ناونیشانە لە گرێبەستدا بەکارهاتووە، ناسڕدرێتەوە — دەتوانیت ناچالاکی بکەیت');
        }
        $this->db->query("DELETE FROM hr_job_titles WHERE id = ?", [$id]);
    }

    private function mustExist(int $id): void
    {
        if (!$this->get($id)) {
            throw new InvalidArgumentException('ناونیشانەکە نەدۆزرایەوە');
        }
    }

    /** One space between words, none around: two spellings that look the same are the same. */
    private static function clean(string $title): string
    {
        return mb_substr(trim((string)preg_replace('/[\s\x{00A0}]+/u', ' ', $title)), 0, self::MAX);
    }
}
