<?php

declare(strict_types=1);

/** Standalone read-only dependency comparison. Does not output PII or answer text. */
final class Exam28DependencyReview
{
    private const SOURCE = 'fs_beget_exam_source_20261113';
    private const TARGET = 'fs_exam28_trial_20261113';
    private PDO $db;

    public function __construct()
    {
        $this->db = new PDO('mysql:host=localhost;charset=utf8mb4', 'root', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    private function rows(string $sql, array $args = []): array
    {
        $q = $this->db->prepare($sql);
        $q->execute($args);
        return $q->fetchAll();
    }

    private function summary(mixed $v): array
    {
        if ($v === null || is_bool($v) || is_int($v) || is_float($v)) {
            return ['type' => get_debug_type($v), 'value' => $v];
        }
        if (is_string($v) && preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $v)) {
            return ['type' => 'numeric_string', 'value' => $v];
        }
        return ['type' => get_debug_type($v), 'length' => is_array($v) ? count($v) : strlen((string) $v)];
    }

    private function differences(mixed $s, mixed $t, string $path = '$'): array
    {
        if (is_array($s) && is_array($t)) {
            $result = [];
            foreach (array_unique(array_merge(array_keys($s), array_keys($t))) as $k) {
                $next = $path . '.' . $k;
                if (!array_key_exists($k, $s) || !array_key_exists($k, $t)) {
                    $result[] = ['path' => $next, 'source_present' => array_key_exists($k, $s),
                        'target_present' => array_key_exists($k, $t),
                        'source' => array_key_exists($k, $s) ? $this->summary($s[$k]) : null,
                        'target' => array_key_exists($k, $t) ? $this->summary($t[$k]) : null];
                } else {
                    array_push($result, ...$this->differences($s[$k], $t[$k], $next));
                }
            }
            return $result;
        }
        return $s === $t ? [] : [['path' => $path, 'source' => $this->summary($s), 'target' => $this->summary($t)]];
    }

    public function run(): array
    {
        $this->db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        try {
            $events = [];
            foreach ([1, 2] as $id) {
                $s = $this->rows('SELECT variant_snapshot FROM `' . self::SOURCE . '`.wp_fs_lms_exam_events WHERE id=?', [$id]);
                $t = $this->rows('SELECT variant_snapshot FROM `' . self::TARGET . '`.wp_fs_lms_exam_events WHERE id=?', [$id]);
                if (count($s) !== 1 || count($t) !== 1) {
                    throw new RuntimeException('Missing event');
                }
                $events[] = ['event_id' => $id, 'differences' => $this->differences(
                    json_decode($s[0]['variant_snapshot'], true, 512, JSON_THROW_ON_ERROR),
                    json_decode($t[0]['variant_snapshot'], true, 512, JSON_THROW_ON_ERROR)
                )];
            }
            $sources = [];
            $ids = $this->rows('SELECT DISTINCT p.source_id FROM `' . self::SOURCE . '`.wp_fs_lms_assessment_attempts a JOIN `' . self::SOURCE . '`.wp_fs_lms_exam_participations p ON p.id=a.exam_participation_id WHERE a.id BETWEEN 27 AND 41 AND p.source_id IS NOT NULL ORDER BY p.source_id');
            foreach ($ids as $item) {
                $id = (int) $item['source_id'];
                $s = $this->rows('SELECT * FROM `' . self::SOURCE . '`.wp_fs_lms_exam_sources WHERE id=?', [$id]);
                if (count($s) !== 1) {
                    $sources[] = ['source_id' => $id, 'missing_in_source' => true];
                    continue;
                }
                $s = $s[0];
                $candidates = $this->rows('SELECT * FROM `' . self::TARGET . '`.wp_fs_lms_exam_sources WHERE event_id=? AND BINARY school_key=BINARY ? AND BINARY school_name_normalized=BINARY ? AND grade <=> ? AND BINARY teacher_name <=> BINARY ?', [$s['event_id'], $s['school_key'], $s['school_name_normalized'], $s['grade'], $s['teacher_name']]);
                $sources[] = ['source_id' => $id, 'event_id' => (int) $s['event_id'],
                    'candidate_target_ids' => array_map('intval', array_column($candidates, 'id'))];
            }
            $tokens = $this->rows('SELECT purpose,COUNT(*) AS total FROM `' . self::SOURCE . '`.wp_fs_lms_exam_access_tokens WHERE (purpose=\'result\' AND target_id BETWEEN 27 AND 41) GROUP BY purpose');
            $schema = $this->rows('SELECT table_name,column_name,column_type,is_nullable,column_default,extra FROM information_schema.columns WHERE table_schema=? AND table_name IN (\'wp_fs_lms_assessment_attempts\',\'wp_fs_lms_assessment_answers\',\'wp_fs_lms_exam_participants\',\'wp_fs_lms_exam_participations\',\'wp_fs_lms_exam_registrations\',\'wp_fs_lms_exam_sources\',\'wp_fs_lms_consents\',\'wp_fs_lms_consent_change_log\') ORDER BY table_name,ordinal_position', [self::TARGET]);
            $sourceAnswers = $this->rows('SELECT a.attempt_id,COUNT(*) AS answers,SUM(a.score) AS answer_score_sum,MAX(t.total_score) AS total_score FROM `' . self::SOURCE . '`.wp_fs_lms_assessment_answers a JOIN `' . self::SOURCE . '`.wp_fs_lms_assessment_attempts t ON t.id=a.attempt_id WHERE t.id BETWEEN 27 AND 41 GROUP BY a.attempt_id ORDER BY a.attempt_id');
            return ['read_only' => true, 'event_snapshot_differences' => $events,
                'school_source_mapping' => $sources, 'result_tokens_by_legacy_purpose' => $tokens,
                'source_score_summaries' => $sourceAnswers, 'target_columns' => $schema];
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
        }
    }
}

try {
    echo json_encode((new Exam28DependencyReview())->run(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Dependency review failed (' . get_class($e) . '). No changes requested.' . PHP_EOL);
    exit(1);
}
