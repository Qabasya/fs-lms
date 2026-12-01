<?php

declare(strict_types=1);

/** Standalone read-only review. Run as root on the VPS; never bootstraps WP. */
final class Exam28Review
{
    private const SOURCE = 'fs_beget_exam_source_20261113';
    private const TARGET = 'fs_exam28_trial_20261113';
    private PDO $db;
    private array $issues = [];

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

    private function table(string $suffix, bool $source = false): string
    {
        if (!preg_match('/^[a-z_]+$/D', $suffix)) {
            throw new RuntimeException('Invalid table identifier');
        }
        return '`' . ($source ? self::SOURCE : self::TARGET) . '`.`wp_fs_lms_' . $suffix . '`';
    }

    private function one(string $suffix, int $id, bool $source = false): ?array
    {
        return $this->rows('SELECT * FROM ' . $this->table($suffix, $source) . ' WHERE id=?', [$id])[0] ?? null;
    }

    private function issue(int $attempt, string $code): void
    {
        $this->issues[] = ['source_attempt_id' => $attempt, 'code' => $code];
    }

    private function canonical(mixed $value): mixed
    {
        if (is_array($value)) {
            if (!array_is_list($value)) {
                ksort($value);
            }
            foreach ($value as &$item) {
                $item = $this->canonical($item);
            }
            unset($item);
        }
        return $value;
    }

    private function snapshot(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        return json_encode($this->canonical(json_decode($value, true, 512, JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR);
    }

    private function fileReferences(mixed $value): int
    {
        if (!is_array($value)) {
            return 0;
        }
        $count = 0;
        foreach ($value as $key => $child) {
            if ($key === 'files' && is_array($child)) {
                $count += count($child);
            } else {
                $count += $this->fileReferences($child);
            }
        }
        return $count;
    }

    public function run(): array
    {
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        try {
            $attempts = $this->rows('SELECT * FROM ' . $this->table('assessment_attempts', true)
                . ' WHERE started_at >= ? AND started_at < ? ORDER BY id', ['2026-10-28 00:00:00', '2026-10-29 00:00:00']);
            if (array_map('intval', array_column($attempts, 'id')) !== range(27, 41)) {
                throw new RuntimeException('Source selection differs from reviewed attempts 27..41');
            }
            $report = [];
            $answersTotal = 0;
            $allTasks = [];
            foreach ($attempts as $a) {
                $id = (int) $a['id'];
                $sp = $this->one('exam_participations', (int) $a['exam_participation_id'], true);
                $sr = $this->one('exam_registrations', (int) $a['exam_registration_id'], true);
                if (!$sp || !$sr || (int) $sr['participation_id'] !== (int) $sp['id']) {
                    throw new RuntimeException('Invalid source participation/registration graph at attempt ' . $id);
                }
                $person = $this->one('exam_participants', (int) $sp['participant_id'], true);
                if (!$person) {
                    throw new RuntimeException('Missing source participant at attempt ' . $id);
                }
                if ($a['status'] !== 'graded' || $a['group_id'] !== null || $a['group_lesson_id'] !== null) {
                    $this->issue($id, 'unexpected_attempt_scope_or_status');
                }
                if ($person['person_id'] !== null) {
                    $candidates = $this->rows('SELECT * FROM ' . $this->table('exam_participants') . ' WHERE person_id=?', [$person['person_id']]);
                    $match = 'person_id';
                } else {
                    $clauses = [];
                    $params = [];
                    foreach (['name_hash', 'phone_hash'] as $field) {
                        if (($person[$field] ?? '') !== '') {
                            $clauses[] = 'BINARY `' . $field . '`=BINARY ?';
                            $params[] = $person[$field];
                        }
                    }
                    $candidates = $clauses ? $this->rows('SELECT * FROM ' . $this->table('exam_participants')
                        . ' WHERE ' . implode(' OR ', $clauses), $params) : [];
                    $match = 'guest_hashes';
                }
                if (count($candidates) > 1) {
                    $this->issue($id, 'ambiguous_participant');
                }
                $participant = count($candidates) === 1 ? $candidates[0] : null;
                if ($participant && $person['person_id'] === null) {
                    foreach (['name_hash', 'phone_hash'] as $field) {
                        if ($person[$field] !== $participant[$field]) {
                            $this->issue($id, 'partial_guest_identity_match');
                        }
                    }
                }
                $parts = $participant ? $this->rows('SELECT * FROM ' . $this->table('exam_participations')
                    . ' WHERE event_id=? AND participant_id=?', [$sp['event_id'], $participant['id']]) : [];
                $part = count($parts) === 1 ? $parts[0] : null;
                if ($part) {
                    $existing = $this->rows('SELECT id,status FROM ' . $this->table('assessment_attempts')
                        . ' WHERE exam_participation_id=?', [$part['id']]);
                    if ($existing || $part['current_attempt_id'] !== null || $part['active_registration_id'] !== null) {
                        $this->issue($id, 'existing_attempt_or_active_pointer_requires_review');
                    }
                }
                $regs = $part ? $this->rows('SELECT id,session_id,status,active_slot,seat_no,missed_at FROM '
                    . $this->table('exam_registrations') . ' WHERE participation_id=? ORDER BY id', [$part['id']]) : [];
                $ss = $this->one('exam_sessions', (int) $sr['session_id'], true);
                $ts = $this->one('exam_sessions', (int) $sr['session_id']);
                $sessionOk = $ss && $ts;
                foreach (['event_id', 'assessment_id', 'scheduled_at'] as $field) {
                    if (!$ss || !$ts || $ss[$field] !== $ts[$field]) {
                        $sessionOk = false;
                    }
                }
                if (!$sessionOk) {
                    $this->issue($id, 'session_mismatch');
                }
                $se = $this->one('exam_events', (int) $sp['event_id'], true);
                $te = $this->one('exam_events', (int) $sp['event_id']);
                $snapshotOk = $se && $te && $this->snapshot($se['variant_snapshot']) !== ''
                    && $this->snapshot($se['variant_snapshot']) === $this->snapshot($te['variant_snapshot']);
                if (!$snapshotOk) {
                    $this->issue($id, 'event_variant_snapshot_mismatch');
                }
                $answers = $this->rows('SELECT * FROM ' . $this->table('assessment_answers', true) . ' WHERE attempt_id=? ORDER BY id', [$id]);
                $files = 0;
                foreach ($answers as $answer) {
                    $allTasks[(int) $answer['task_id']] = true;
                    $decoded = json_decode((string) $answer['answer_text'], true);
                    $files += $this->fileReferences($decoded);
                }
                if ($files) {
                    $this->issue($id, 'answer_files_require_review');
                }
                $answersTotal += count($answers);
                $conflictingNaturalKeys = $a['student_person_id'] === null ? [] : $this->rows('SELECT id FROM '
                    . $this->table('assessment_attempts') . ' WHERE assessment_id=? AND student_person_id=? AND attempt_number=?',
                    [$a['assessment_id'], $a['student_person_id'], $a['attempt_number']]);
                if ($conflictingNaturalKeys) {
                    $this->issue($id, 'attempt_unique_key_conflict');
                }
                $apps = $this->rows('SELECT id,state,is_held,source_id,participation_id,registration_id,consent_refs FROM '
                    . $this->table('exam_guest_applications', true) . ' WHERE participation_id=? ORDER BY id', [$sp['id']]);
                $report[] = [
                    'source_attempt_id' => $id,
                    'source_participant_id' => (int) $person['id'],
                    'target_participant_id' => $participant ? (int) $participant['id'] : null,
                    'participant_match' => $participant ? $match : 'new_participant_needed',
                    'source_participation_id' => (int) $sp['id'],
                    'target_participation_id' => $part ? (int) $part['id'] : null,
                    'source_registration_id' => (int) $sr['id'],
                    'source_registration_status' => $sr['status'],
                    'source_session_id' => (int) $sr['session_id'],
                    'target_registrations' => $regs,
                    'session_matches' => (bool) $sessionOk,
                    'event_variant_snapshot_matches' => (bool) $snapshotOk,
                    'answers' => count($answers),
                    'answer_file_references' => $files,
                    'source_guest_applications' => array_map(static fn(array $app): array => [
                        'id' => (int) $app['id'], 'state' => $app['state'], 'is_held' => (int) $app['is_held'],
                        'source_id' => $app['source_id'],
                        'has_consent_refs' => !in_array($app['consent_refs'], [null, '', '[]', '{}'], true),
                    ], $apps),
                    'source_has_consent_refs' => !in_array($sp['consent_refs'], [null, '', '[]', '{}'], true),
                ];
            }
            $missingTasks = [];
            foreach (array_keys($allTasks) as $task) {
                $post = $this->rows('SELECT ID,post_type FROM `' . self::TARGET . '`.`wp_posts` WHERE ID=?', [$task]);
                if (!$post || !str_ends_with($post[0]['post_type'], '_tasks')) {
                    $missingTasks[] = $task;
                }
            }
            if ($missingTasks) {
                $this->issues[] = ['code' => 'missing_task_definitions', 'ids' => $missingTasks];
            }
            $schemaDifferences = $this->rows('SELECT s.table_name,s.column_name,s.column_type AS source_type,t.column_type AS target_type FROM information_schema.columns s LEFT JOIN information_schema.columns t ON t.table_schema=? AND t.table_name=s.table_name AND t.column_name=s.column_name WHERE s.table_schema=? AND s.table_name IN (\'wp_fs_lms_assessment_attempts\',\'wp_fs_lms_assessment_answers\',\'wp_fs_lms_exam_participants\',\'wp_fs_lms_exam_participations\',\'wp_fs_lms_exam_registrations\') AND (t.column_name IS NULL OR s.column_type<>t.column_type OR s.is_nullable<>t.is_nullable)', [self::TARGET, self::SOURCE]);
            return [
                'read_only' => true, 'source' => self::SOURCE, 'target' => self::TARGET,
                'source_attempts' => count($attempts), 'source_answers' => $answersTotal,
                'task_definitions_present' => count($allTasks) - count($missingTasks),
                'source_column_differences' => $schemaDifferences,
                'issues' => $this->issues, 'attempts' => $report,
                'note' => 'Review only. No data was written; guest decryption and full task-definition compatibility are not proved by this report.',
            ];
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
        }
    }
}

try {
    echo json_encode((new Exam28Review())->run(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $e) {
    // Never print driver messages: they may include query values or credentials.
    fwrite(STDERR, 'Review failed (' . get_class($e) . '). No changes were requested. Check connectivity/schema.' . PHP_EOL);
    exit(1);
}
