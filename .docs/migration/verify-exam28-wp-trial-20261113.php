<?php

declare(strict_types=1);

/** Read-only application acceptance; invoke via wp eval-file, not directly. */
final class VerifyExam28WpTrial
{
    private const TARGET = 'fs_exam28_trial_20261113';
    private const MAP = [
        ['source_attempt_id' => 27, 'target_attempt_id' => 62, 'target_participant_id' => 85, 'target_participation_id' => 85, 'target_registration_id' => 91],
        ['source_attempt_id' => 28, 'target_attempt_id' => 63, 'target_participant_id' => 82, 'target_participation_id' => 82, 'target_registration_id' => 88],
        ['source_attempt_id' => 29, 'target_attempt_id' => 64, 'target_participant_id' => 71, 'target_participation_id' => 71, 'target_registration_id' => 77],
        ['source_attempt_id' => 30, 'target_attempt_id' => 65, 'target_participant_id' => 84, 'target_participation_id' => 84, 'target_registration_id' => 90],
        ['source_attempt_id' => 31, 'target_attempt_id' => 66, 'target_participant_id' => 76, 'target_participation_id' => 76, 'target_registration_id' => 82],
        ['source_attempt_id' => 32, 'target_attempt_id' => 67, 'target_participant_id' => 15, 'target_participation_id' => 15, 'target_registration_id' => 19],
        ['source_attempt_id' => 33, 'target_attempt_id' => 68, 'target_participant_id' => 38, 'target_participation_id' => 38, 'target_registration_id' => 42],
        ['source_attempt_id' => 34, 'target_attempt_id' => 69, 'target_participant_id' => 40, 'target_participation_id' => 40, 'target_registration_id' => 44],
        ['source_attempt_id' => 35, 'target_attempt_id' => 70, 'target_participant_id' => 35, 'target_participation_id' => 35, 'target_registration_id' => 39],
        ['source_attempt_id' => 36, 'target_attempt_id' => 71, 'target_participant_id' => 13, 'target_participation_id' => 13, 'target_registration_id' => 17],
        ['source_attempt_id' => 37, 'target_attempt_id' => 72, 'target_participant_id' => 28, 'target_participation_id' => 28, 'target_registration_id' => 32],
        ['source_attempt_id' => 38, 'target_attempt_id' => 73, 'target_participant_id' => 1, 'target_participation_id' => 1, 'target_registration_id' => 48],
        ['source_attempt_id' => 39, 'target_attempt_id' => 74, 'target_participant_id' => 7, 'target_participation_id' => 7, 'target_registration_id' => 11],
        ['source_attempt_id' => 40, 'target_attempt_id' => 75, 'target_participant_id' => 12, 'target_participation_id' => 12, 'target_registration_id' => 16],
        ['source_attempt_id' => 41, 'target_attempt_id' => 76, 'target_participant_id' => 117, 'target_participation_id' => 117, 'target_registration_id' => 127],
    ];
    private const SCORES = [27 => 9, 28 => 12, 29 => 17, 30 => 12, 31 => 15,
        32 => 16, 33 => 14, 34 => 9, 35 => 6, 36 => 16, 37 => 19,
        38 => 15, 39 => 9, 40 => 1, 41 => 10];

    public function run(): array
    {
        global $wpdb;
        if (wp_using_ext_object_cache()) {
            throw new RuntimeException('External object cache enabled; isolate the cache before checking a different database.');
        }
        $wpdb->select(self::TARGET);
        if ($wpdb->get_var('SELECT DATABASE()') !== self::TARGET) {
            throw new RuntimeException('Trial database not selected');
        }
        if (false === $wpdb->query('START TRANSACTION READ ONLY')) {
            throw new RuntimeException('Cannot start read-only transaction');
        }
        try {
            $container = new \Inc\Core\Container();
            $attempts = $container->get(\Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository::class);
            $participations = $container->get(\Inc\Repositories\WPDBRepositories\ExamParticipationRepository::class);
            $events = $container->get(\Inc\Repositories\WPDBRepositories\ExamEventRepository::class);
            $scores = $container->get(\Inc\Services\Exam\ExamScoreService::class);
            $issues = [];
            $rows = [];
            $seen = [];
            foreach (self::MAP as $map) {
                $sourceId = (int) $map['source_attempt_id'];
                $targetId = (int) $map['target_attempt_id'];
                if (!array_key_exists($sourceId, self::SCORES) || isset($seen[$sourceId])) {
                    throw new RuntimeException('Unexpected or repeated source attempt in report');
                }
                $seen[$sourceId] = true;
                $attempt = $attempts->find($targetId);
                $part = $participations->find((int) $map['target_participation_id']);
                if (!$attempt || !$part || $attempt->examParticipationId !== $part->id
                    || $part->participantId !== (int) $map['target_participant_id']
                    || (int) $part->currentAttemptId !== $targetId
                    || (int) $part->activeRegistrationId !== (int) $map['target_registration_id']
                    || (int) $attempt->examRegistrationId !== (int) $map['target_registration_id']) {
                    $issues[] = ['source_attempt_id' => $sourceId, 'code' => 'application_graph_mismatch'];
                    continue;
                }
                $event = $events->find($part->eventId);
                if (!$event) {
                    $issues[] = ['source_attempt_id' => $sourceId, 'code' => 'event_not_found'];
                    continue;
                }
                $summary = $scores->summarize($attempt, $event);
                if ($summary['primary'] !== self::SCORES[$sourceId]
                    || $summary['pending'] || !$summary['final']) {
                    $issues[] = ['source_attempt_id' => $sourceId, 'code' => 'unexpected_score_or_pending_result'];
                }
                $rows[] = ['source_attempt_id' => $sourceId, 'target_attempt_id' => $targetId,
                    'primary' => $summary['primary'], 'primary_max' => $summary['primary_max'],
                    'secondary' => $summary['secondary'], 'grade' => $summary['grade'],
                    'final' => $summary['final']];
            }
            return ['read_only' => true, 'target' => self::TARGET,
                'passed' => !$issues && count($rows) === 15,
                'attempts_checked' => count($rows), 'issues' => $issues, 'results' => $rows,
                'note' => 'Application score summary and graph checked. This does not test browser UI or delivery of guest links.'];
        } finally {
            $wpdb->query('ROLLBACK');
        }
    }
}

try {
    if (!defined('WP_CLI') || !WP_CLI) {
        throw new RuntimeException('Use wp eval-file');
    }
    echo json_encode((new VerifyExam28WpTrial())->run(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Application verification failed (' . get_class($e) . '). No writes requested.' . PHP_EOL);
    exit(1);
}
