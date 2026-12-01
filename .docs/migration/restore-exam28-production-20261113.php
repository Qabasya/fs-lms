<?php

declare(strict_types=1);

/** One-time production restore derived from the rehearsed trial. Requires maintenance and a fresh backup. */
final class RestoreExam28Production
{
    private const SOURCE = 'fs_beget_exam_source_20261113';
    private const TARGET = 'fs_lms';
    private const WRITABLE = ['assessment_attempts', 'assessment_answers', 'exam_participants',
        'exam_participations', 'exam_registrations', 'exam_sessions', 'consents'];
    private PDO $db;
    private array $expectedRows = [];
    private array $beforeHashes = [];
    private array $maps = [];
    private array $consents = [];
    private int $removedFiles = 0;

    public function __construct()
    {
        $this->db = new PDO('mysql:host=localhost;charset=utf8mb4', 'root', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    private function demand(bool $ok, string $message): void
    {
        if (!$ok) {
            throw new RuntimeException($message);
        }
    }

    private function query(string $sql, array $args = []): array
    {
        $q = $this->db->prepare($sql);
        $q->execute($args);
        return $q->fetchAll();
    }

    private function table(string $suffix, bool $source = false): string
    {
        $this->demand((bool) preg_match('/^[a-z_]+$/D', $suffix), 'Invalid identifier');
        return '`' . ($source ? self::SOURCE : self::TARGET) . '`.`wp_fs_lms_' . $suffix . '`';
    }

    private function one(string $suffix, int $id, bool $source = false): array
    {
        $rows = $this->query('SELECT * FROM ' . $this->table($suffix, $source) . ' WHERE id=?', [$id]);
        $this->demand(count($rows) === 1, 'Missing row: ' . $suffix . '/' . $id);
        return $rows[0];
    }

    private function normalize(array $row): array
    {
        ksort($row);
        return array_map(static fn(mixed $v): ?string => $v === null ? null : (string) $v, $row);
    }

    private function digest(array $rows): string
    {
        $hashes = array_map(fn(array $r): string => hash('sha256', serialize($this->normalize($r))), $rows);
        sort($hashes, SORT_STRING);
        return hash('sha256', implode('', $hashes));
    }

    private function snapshot(): void
    {
        $tables = $this->query('SELECT table_name,engine FROM information_schema.tables WHERE table_schema=? AND table_type=\'BASE TABLE\' ORDER BY table_name', [self::TARGET]);
        $this->demand(count($tables) >= 100, 'Trial does not look like a full production clone');
        foreach ($tables as $item) {
            $name = $item['table_name'];
            $this->demand((bool) preg_match('/^[a-zA-Z0-9_]+$/D', $name), 'Unexpected table name');
            $rows = $this->query('SELECT * FROM `' . self::TARGET . '`.`' . $name . '`');
            $this->beforeHashes[$name] = $this->digest($rows);
            foreach (self::WRITABLE as $suffix) {
                if ($name === 'wp_fs_lms_' . $suffix) {
                    $this->demand($item['engine'] === 'InnoDB', 'Nontransactional target: ' . $name);
                    $this->expectedRows[$suffix] = [];
                    foreach ($rows as $row) {
                        $this->expectedRows[$suffix][(int) $row['id']] = $this->normalize($row);
                    }
                }
            }
        }
        $this->demand(count($this->expectedRows) === count(self::WRITABLE), 'Missing writable table');
    }

    private function insert(string $suffix, array $row): int
    {
        $this->demand(in_array($suffix, self::WRITABLE, true), 'Write outside whitelist');
        unset($row['id']);
        $columns = array_keys($row);
        foreach ($columns as $column) {
            $this->demand((bool) preg_match('/^[a-z_]+$/D', $column), 'Invalid column');
        }
        $q = $this->db->prepare('INSERT INTO ' . $this->table($suffix) . ' (`' . implode('`,`', $columns)
            . '`) VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')');
        $q->execute(array_values($row));
        $id = (int) $this->db->lastInsertId();
        $this->demand($id > 0 && !isset($this->expectedRows[$suffix][$id]), 'Unexpected inserted ID');
        $expected = $this->normalize(['id' => $id] + $row);
        $actual = $this->normalize($this->one($suffix, $id));
        $this->demand($actual === $expected, 'Inserted payload mismatch: ' . $suffix . '/' . $id);
        $this->expectedRows[$suffix][$id] = $expected;
        return $id;
    }

    private function update(string $suffix, int $id, array $changes): void
    {
        $this->demand(isset($this->expectedRows[$suffix][$id]), 'Update outside expected rows');
        $sets = [];
        foreach ($changes as $key => $value) {
            $this->demand($key !== 'id' && (bool) preg_match('/^[a-z_]+$/D', $key), 'Invalid update column');
            $sets[] = '`' . $key . '`=?';
        }
        $q = $this->db->prepare('UPDATE ' . $this->table($suffix) . ' SET ' . implode(',', $sets) . ' WHERE id=?');
        $q->execute([...array_values($changes), $id]);
        $this->expectedRows[$suffix][$id] = $this->normalize(array_replace($this->expectedRows[$suffix][$id], $changes));
    }

    private function consentRefs(?string $json): ?string
    {
        if ($json === null || $json === '') {
            return $json;
        }
        $refs = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->demand(is_array($refs), 'Invalid consent reference object');
        foreach ($refs as $type => &$id) {
            $this->demand(is_numeric($id) && (int) $id > 0, 'Unexpected consent reference');
            $oldId = (int) $id;
            if (!isset($this->consents[$oldId])) {
                $s = $this->one('consents', $oldId, true);
                $this->demand($s['application_id'] === null && $s['person_id'] === null
                    && $s['signed_for_person_id'] === null, 'New guest consent has external person/application dependency');
                $matches = [];
                foreach ($this->expectedRows['consents'] as $targetId => $target) {
                    $source = $s;
                    unset($source['id']);
                    $copy = $target;
                    unset($copy['id']);
                    if ($this->normalize($source) === $this->normalize($copy)) {
                        $matches[] = $targetId;
                    }
                }
                $this->demand(count($matches) <= 1, 'Ambiguous consent');
                $this->consents[$oldId] = $matches ? (int) $matches[0] : $this->insert('consents', $s);
            }
            $id = $this->consents[$oldId];
        }
        unset($id);
        return json_encode($refs, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function stripFiles(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        foreach ($node as $key => &$value) {
            if ($key === 'files' && is_array($value)) {
                $this->removedFiles += count($value);
                $value = [];
            } else {
                $value = $this->stripFiles($value);
            }
        }
        unset($value);
        return $node;
    }

    private function validateTasks(array $attempts): void
    {
        $sets = [];
        foreach ($attempts as $a) {
            $answers = $this->query('SELECT * FROM ' . $this->table('assessment_answers', true) . ' WHERE attempt_id=? ORDER BY id', [$a['id']]);
            $ids = array_map('intval', array_column($answers, 'task_id'));
            sort($ids, SORT_NUMERIC);
            $aid = (int) $a['assessment_id'];
            $this->demand(!isset($sets[$aid]) || $sets[$aid] === $ids, 'Different task sets within one assessment');
            $sets[$aid] = $ids;
            $score = array_sum(array_map(static fn(array $r): float => (float) $r['score'], $answers));
            $this->demand(abs($score - (float) $a['total_score']) < 0.001, 'Score sum mismatch at source attempt ' . $a['id']);
        }
        foreach ($sets as $aid => $ids) {
            $meta = $this->query('SELECT meta_value FROM `' . self::TARGET . '`.wp_postmeta WHERE post_id=? AND meta_key=\'fs_lms_meta\'', [$aid]);
            $this->demand(count($meta) === 1, 'Missing or duplicate assessment metadata');
            $data = unserialize($meta[0]['meta_value'], ['allowed_classes' => false]);
            $this->demand(is_array($data) && is_array($data['task_ids'] ?? null), 'Invalid assessment metadata');
            $targetIds = array_map('intval', $data['task_ids']);
            sort($targetIds, SORT_NUMERIC);
            $this->demand($ids === $targetIds, 'Answer task IDs differ from saved assessment ' . $aid);
        }
    }

    public function run(): array
    {
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->beginTransaction();
        try {
            $attempts = $this->query('SELECT * FROM ' . $this->table('assessment_attempts', true)
                . ' WHERE started_at>=? AND started_at<? ORDER BY id', ['2026-10-28 00:00:00', '2026-10-29 00:00:00']);
            $this->demand(array_map('intval', array_column($attempts, 'id')) === range(27, 41), 'Unexpected attempt selection');
            $this->validateTasks($attempts);
            $this->snapshot();
            $sessionIds = [];
            $answerCount = 0;
            $newParticipants = 0;
            $newParticipations = 0;
            $restoredRegistrations = 0;
            $newRegistrations = 0;
            foreach ($attempts as $attempt) {
                $oldId = (int) $attempt['id'];
                $this->demand($attempt['status'] === 'graded' && $attempt['group_id'] === null && $attempt['group_lesson_id'] === null, 'Unexpected attempt scope');
                $sp = $this->one('exam_participations', (int) $attempt['exam_participation_id'], true);
                $person = $this->one('exam_participants', (int) $sp['participant_id'], true);
                $sr = $this->one('exam_registrations', (int) $attempt['exam_registration_id'], true);
                $this->demand((int) $sr['participation_id'] === (int) $sp['id'] && $sr['status'] === 'confirmed'
                    && (int) $sr['active_slot'] === 1 && $sr['seat_no'] === null, 'Unexpected source registration');
                $this->demand($attempt['student_person_id'] === $person['person_id'], 'Attempt/person inconsistency');
                $ss = $this->one('exam_sessions', (int) $sr['session_id'], true);
                $ts = $this->one('exam_sessions', (int) $sr['session_id']);
                foreach (['event_id', 'assessment_id', 'scheduled_at'] as $key) {
                    $this->demand($ss[$key] === $ts[$key], 'Session mismatch');
                }
                $this->demand((int) $ss['event_id'] === (int) $sp['event_id'] && (int) $ss['assessment_id'] === (int) $attempt['assessment_id'], 'Source session/attempt mismatch');
                if ($sp['source_id'] !== null) {
                    $school = $this->one('exam_sources', (int) $sp['source_id'], true);
                    $currentSchool = $this->one('exam_sources', (int) $sp['source_id']);
                    foreach (['event_id', 'school_key', 'school_name_normalized', 'grade', 'teacher_name'] as $key) {
                        $this->demand($school[$key] === $currentSchool[$key], 'School source identity differs');
                    }
                }
                if ($person['person_id'] !== null) {
                    $matches = $this->query('SELECT * FROM ' . $this->table('exam_participants') . ' WHERE person_id=?', [$person['person_id']]);
                } else {
                    $this->demand(!empty($person['name_hash']) && !empty($person['phone_hash']), 'Guest identity hashes absent');
                    $matches = $this->query('SELECT * FROM ' . $this->table('exam_participants') . ' WHERE BINARY name_hash=BINARY ? OR BINARY phone_hash=BINARY ?', [$person['name_hash'], $person['phone_hash']]);
                    foreach ($matches as $match) {
                        $this->demand($match['person_id'] === null && $match['name_hash'] === $person['name_hash'] && $match['phone_hash'] === $person['phone_hash'], 'Partial guest identity match');
                    }
                }
                $this->demand(count($matches) <= 1, 'Ambiguous participant');
                if (!$matches) {
                    $this->demand((int) $person['id'] === 90 && $oldId === 41 && $person['anonymized_at'] === null, 'Unreviewed missing participant');
                    $participantId = $this->insert('exam_participants', $person);
                    $newParticipants++;
                } else {
                    $participantId = (int) $matches[0]['id'];
                }
                $parts = $this->query('SELECT * FROM ' . $this->table('exam_participations') . ' WHERE event_id=? AND participant_id=?', [$sp['event_id'], $participantId]);
                $this->demand(count($parts) <= 1, 'Ambiguous participation');
                if ($parts) {
                    $part = $parts[0];
                    $partId = (int) $part['id'];
                    $this->demand($part['current_attempt_id'] === null && $part['active_registration_id'] === null, 'Participation already has active pointers');
                    $this->demand($part['source_id'] === $sp['source_id'] && $part['audience'] === $sp['audience'], 'Participation source/audience differs');
                } else {
                    $this->demand($oldId === 41, 'Unreviewed new participation');
                    $part = $sp;
                    $part['participant_id'] = $participantId;
                    $part['active_registration_id'] = null;
                    $part['current_attempt_id'] = null;
                    $part['consent_refs'] = $this->consentRefs($sp['consent_refs']);
                    $partId = $this->insert('exam_participations', $part);
                    $part = $this->one('exam_participations', $partId);
                    $newParticipations++;
                }
                $existingAttempts = $this->query('SELECT id FROM ' . $this->table('assessment_attempts') . ' WHERE exam_participation_id=?', [$partId]);
                $this->demand(!$existingAttempts, 'Attempt already restored; do not rerun');
                $activeRegs = $this->query('SELECT id FROM ' . $this->table('exam_registrations') . ' WHERE participation_id=? AND active_slot=1', [$partId]);
                $this->demand(!$activeRegs, 'Unexpected active registration');
                $regs = $this->query('SELECT * FROM ' . $this->table('exam_registrations') . ' WHERE participation_id=? AND session_id=? AND request_key <=> ? AND created_at=?', [$partId, $sr['session_id'], $sr['request_key'], $sr['created_at']]);
                if ($regs) {
                    $this->demand(count($regs) === 1, 'Ambiguous registration');
                    $reg = $regs[0];
                    $this->demand($reg['status'] === 'missed' && $reg['active_slot'] === null && $reg['seat_no'] === null
                        && $reg['missed_at'] === '2026-11-04 12:15:04', 'Registration differs from reviewed automatic absence');
                    $regId = (int) $reg['id'];
                    $this->update('exam_registrations', $regId, [
                        'status' => 'confirmed', 'active_slot' => 1, 'missed_at' => null,
                        'reason' => $sr['reason'], 'arrived_at' => $sr['arrived_at'], 'arrived_by_user_id' => $sr['arrived_by_user_id'],
                    ]);
                    $restoredRegistrations++;
                } else {
                    $this->demand($oldId === 41, 'Reviewed registration not found');
                    $reg = $sr;
                    $reg['participation_id'] = $partId;
                    $regId = $this->insert('exam_registrations', $reg);
                    $newRegistrations++;
                }
                $newAttempt = $attempt;
                $newAttempt['exam_participation_id'] = $partId;
                $newAttempt['exam_registration_id'] = $regId;
                $newAttemptId = $this->insert('assessment_attempts', $newAttempt);
                foreach ($this->query('SELECT * FROM ' . $this->table('assessment_answers', true) . ' WHERE attempt_id=? ORDER BY id', [$oldId]) as $answer) {
                    $newAnswer = $answer;
                    $newAnswer['attempt_id'] = $newAttemptId;
                    $decoded = json_decode((string) $answer['answer_text'], true);
                    $before = $this->removedFiles;
                    if (is_array($decoded)) {
                        $cleaned = $this->stripFiles($decoded);
                        if ($this->removedFiles > $before) {
                            $newAnswer['answer_text'] = json_encode($cleaned, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                        }
                    }
                    $this->insert('assessment_answers', $newAnswer);
                    $answerCount++;
                }
                $this->update('exam_participations', $partId, [
                    'current_attempt_id' => $newAttemptId, 'active_registration_id' => $regId,
                    'version' => (int) $part['version'] + 1, 'updated_at' => gmdate('Y-m-d H:i:s'),
                ]);
                $sessionIds[(int) $sr['session_id']] = true;
                $this->maps[] = ['source_attempt_id' => $oldId, 'target_attempt_id' => $newAttemptId,
                    'target_participant_id' => $participantId, 'target_participation_id' => $partId,
                    'target_registration_id' => $regId];
            }
            $this->demand($answerCount === 395 && $this->removedFiles === 9 && $newParticipants === 1 && $newParticipations === 1
                && $restoredRegistrations === 14 && $newRegistrations === 1, 'Unexpected migration totals');
            foreach (array_keys($sessionIds) as $sid) {
                $regCount = $this->query('SELECT COUNT(*) AS n FROM ' . $this->table('exam_registrations') . ' WHERE session_id=? AND active_slot=1', [$sid]);
                $holdCount = $this->query('SELECT COUNT(*) AS n FROM ' . $this->table('exam_guest_applications') . ' WHERE session_id=? AND is_held=1', [$sid]);
                $session = $this->one('exam_sessions', $sid);
                $this->update('exam_sessions', $sid, ['occupied_count' => (int) $regCount[0]['n'] + (int) $holdCount[0]['n'],
                    'version' => (int) $session['version'] + 1, 'updated_at' => gmdate('Y-m-d H:i:s')]);
            }
            $protected = 0;
            foreach ($this->beforeHashes as $name => $hash) {
                $rows = $this->query('SELECT * FROM `' . self::TARGET . '`.`' . $name . '`');
                $suffix = str_starts_with($name, 'wp_fs_lms_') ? substr($name, strlen('wp_fs_lms_')) : '';
                if (isset($this->expectedRows[$suffix])) {
                    $this->demand($this->digest($rows) === $this->digest(array_values($this->expectedRows[$suffix])), 'Expected payload differs in ' . $name);
                } else {
                    $this->demand($this->digest($rows) === $hash, 'Protected table changed: ' . $name);
                    $protected++;
                }
            }
            $this->db->commit();
            return ['result' => 'PRODUCTION RESTORE COMMITTED', 'target' => self::TARGET, 'production_written' => true,
                'attempts_created' => 15, 'answers_created' => $answerCount, 'file_references_removed' => $this->removedFiles,
                'participants_created' => $newParticipants, 'participations_created' => $newParticipations,
                'registrations_restored' => $restoredRegistrations, 'registrations_created' => $newRegistrations,
                'consent_mapping' => $this->consents, 'protected_tables_verified' => $protected,
                'existing_rows_and_new_payloads_verified' => true, 'attempt_mapping' => $this->maps,
                'scores_recalculated' => false, 'task_ids_remapped' => false,
                'event_snapshots_changed' => false, 'outbox_replayed' => false,
                'scope' => 'Results and answers only. Guest applications, access tokens, browser sessions and historical logs are not replayed.'];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }
}

if ($argc !== 3 || $argv[1] !== '--apply-production') {
    fwrite(STDERR, 'Usage: sudo php restore-exam28-production-20261113.php --apply-production /home/deploy/migration/production-before-exam28-restore-TIMESTAMP.sql.gz' . PHP_EOL);
    exit(2);
}
try {
    $backup = realpath($argv[2]);
    if ($backup === false || !str_starts_with($backup, '/home/deploy/migration/production-before-exam28-restore-')
        || !str_ends_with($backup, '.sql.gz') || !is_file($backup) || filesize($backup) < 100000
        || filemtime($backup) > time() + 5 || time() - filemtime($backup) > 900) {
        throw new RuntimeException('A fresh production backup is required');
    }
    if (!is_file('/var/www/future-step.ru/.maintenance')
        || time() - filemtime('/var/www/future-step.ru/.maintenance') > 540) {
        throw new RuntimeException('Fresh maintenance mode is required');
    }
    $acceptance = json_decode((string) file_get_contents(__DIR__ . '/exam28-wp-trial-verify.json'), true, 512, JSON_THROW_ON_ERROR);
    if (($acceptance['target'] ?? '') !== 'fs_exam28_trial_20261113'
        || ($acceptance['passed'] ?? false) !== true || ($acceptance['attempts_checked'] ?? 0) !== 15) {
        throw new RuntimeException('Successful application acceptance of the trial is required');
    }
    echo json_encode((new RestoreExam28Production())->run(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $e) {
    $message = $e instanceof PDOException ? 'Database operation failed; SQLSTATE=' . $e->getCode() : $e->getMessage();
    fwrite(STDERR, 'PRODUCTION RESTORE FAILED: ' . $message . '. Transaction rolled back if active. Check the report and database before retrying.' . PHP_EOL);
    exit(1);
}
