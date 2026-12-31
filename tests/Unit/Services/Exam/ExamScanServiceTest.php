<?php

declare( strict_types=1 );

namespace Tests\Unit\Services\Exam;

use Inc\DTO\Assessment\AttemptDTO;
use Inc\DTO\Exam\ExamParticipantDTO;
use Inc\DTO\Exam\ExamParticipationDTO;
use Inc\DTO\Exam\ExamReportDTO;
use Inc\DTO\Exam\ExamScanDTO;
use Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository;
use Inc\Repositories\WPDBRepositories\ExamEventRepository;
use Inc\Repositories\WPDBRepositories\ExamParticipantRepository;
use Inc\Repositories\WPDBRepositories\ExamParticipationRepository;
use Inc\Repositories\WPDBRepositories\ExamReportMemberRepository;
use Inc\Repositories\WPDBRepositories\ExamScanRepository;
use Inc\Services\Exam\ExamAccessGuard;
use Inc\Services\Exam\ExamReportService;
use Inc\Services\Exam\ExamResultStatusService;
use Inc\Services\Exam\ExamScanService;
use Inc\Services\Exam\HybridExamReviewService;
use Inc\Shared\CodedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\ExamFixtures;

class ExamScanServiceTest extends TestCase {
	use ExamFixtures;

	private ExamScanRepository&MockObject $scans;
	private AssessmentAttemptRepository&MockObject $attempts;
	private ExamParticipationRepository&MockObject $participations;
	private ExamParticipantRepository&MockObject $participants;
	private ExamAccessGuard&MockObject $guard;
	private ExamReportService&MockObject $reports;
	private ExamReportMemberRepository&MockObject $members;
	private ExamResultStatusService&MockObject $states;
	private ExamScanService $service;
	private \wpdb $originalWpdb;
	private object $trace;
	private ?string $approved = null;
	private bool $anonymized = false;
	private bool $allowed = true;

	protected function setUp(): void {
		parent::setUp();
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->trace = (object) array( 'queries' => array() );
		$GLOBALS['wpdb'] = new class( $this->trace ) extends \wpdb {
			public function __construct( private readonly object $trace ) {}
			public function query( string $sql ): bool|int {
				$this->trace->queries[] = $sql;
				return 1;
			}
		};

		$this->scans = $this->createMock( ExamScanRepository::class );
		$this->attempts = $this->createMock( AssessmentAttemptRepository::class );
		$this->attempts->method( 'find' )->willReturnCallback( fn ( int $id ): ?AttemptDTO => 1 === $id ? $this->attempt() : null );
		$this->participations = $this->createMock( ExamParticipationRepository::class );
		$participation = new ExamParticipationDTO( 7, 3, 4, 'guest', 10, 1, 6, null, true, null, null, null, null, 1, '', '' );
		$this->participations->method( 'find' )->willReturnCallback( static fn ( int $id ): ?ExamParticipationDTO => 7 === $id ? $participation : null );
		$this->participations->method( 'findForUpdate' )->willReturn( $participation );
		$student = new ExamParticipationDTO( 7, 3, 4, 'student', 10, 1, 6, null, true, null, null, null, null, 1, '', '' );
		$this->participations->method( 'findByEventAndPerson' )->willReturnCallback( static fn ( int $event, int $person ): ?ExamParticipationDTO => 3 === $event && 20 === $person ? $student : null );
		$this->participants = $this->createMock( ExamParticipantRepository::class );
		$getPerson = fn (): ExamParticipantDTO => ExamParticipantDTO::fromArray( array( 'id' => 4, 'anonymized_at' => $this->anonymized ? '2026-12-12' : null, 'created_at' => '', 'updated_at' => '' ) );
		$this->participants->method( 'find' )->willReturnCallback( $getPerson );
		$this->participants->method( 'findForUpdate' )->willReturnCallback( $getPerson );
		$events = $this->createStub( ExamEventRepository::class );
		$events->method( 'find' )->willReturn( $this->examEvent() );
		$this->guard = $this->createMock( ExamAccessGuard::class );
		$this->guard->method( 'canConductAttempt' )->willReturnCallback( fn (): bool => $this->allowed );
		$this->guard->method( 'isExamAdministrator' )->willReturn( true );
		$hybrid = $this->createStub( HybridExamReviewService::class );
		$hybrid->method( 'snapshot' )->willReturn( array( 'requires_pdf' => true ) );
		$this->states = $this->createMock( ExamResultStatusService::class );
		$this->reports = $this->createMock( ExamReportService::class );
		$this->members = $this->createMock( ExamReportMemberRepository::class );
		$this->service = new ExamScanService( $this->scans, $this->attempts, $this->participations, $this->participants, $events, $this->guard, $hybrid, $this->states, $this->reports, $this->members );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		parent::tearDown();
	}

	private function attempt(): AttemptDTO {
		return AttemptDTO::fromArray( array( 'id' => 1, 'assessment_id' => 500, 'attempt_number' => 1, 'status' => 'submitted', 'exam_participation_id' => 7, 'result_version' => 2, 'started_at' => '2026-12-12 10:00:00', 'deadline_at' => '2026-12-12 13:55:00', 'approved_at' => $this->approved ) );
	}

	private static function pdf(): string {
		$pdf = "%PDF-1.4\n";
		$offsets = array();
		foreach ( array( '<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>', '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>' ) as $i => $body ) {
			$offsets[] = strlen( $pdf );
			$pdf .= ( $i + 1 ) . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen( $pdf );
		$pdf .= "xref\n0 4\n0000000000 65535 f \n";
		foreach ( $offsets as $offset ) {
			$pdf .= sprintf( "%010d 00000 n \n", $offset );
		}
		return $pdf . "trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
	}

	public function test_save_replaces_one_file_and_preserves_version_transaction(): void {
		$old = new ExamScanDTO( 1, str_repeat( 'a', 32 ), 'old.pdf', 500 );
		$this->scans->method( 'metadata' )->willReturn( $old );
		$this->attempts->expects( self::once() )->method( 'bumpResultVersion' )->with( 1, 2 )->willReturn( true );
		$this->scans->expects( self::once() )->method( 'replace' )->with(
			self::callback( static fn ( ExamScanDTO $scan ): bool => $scan->attemptId === 1 && $scan->id !== $old->id && $scan->name === 'Работа.pdf' && $scan->size === strlen( self::pdf() ) ),
			self::pdf()
		)->willReturn( true );
		$result = $this->service->save( 10, 1, 2, 'Работа.pdf', self::pdf(), '' );
		self::assertSame( 3, $result['result_version'] );
		self::assertSame( array( 'START TRANSACTION', 'COMMIT' ), $this->trace->queries );
	}

	public function test_failed_replacement_rolls_back_version_without_deleting_original(): void {
		$this->attempts->expects( self::once() )->method( 'bumpResultVersion' )->willReturn( true );
		$this->scans->expects( self::once() )->method( 'replace' )->willReturn( false );
		$this->scans->expects( self::never() )->method( 'deleteByAttempt' );
		try {
			$this->service->save( 10, 1, 2, 'a.pdf', self::pdf(), '' );
			self::fail( 'Expected failed upload' );
		} catch ( CodedException ) {
			self::assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), $this->trace->queries );
		}
	}

	public function test_stale_version_and_missing_approval_reason_never_replace(): void {
		$this->scans->expects( self::never() )->method( 'replace' );
		$this->attempts->expects( self::once() )->method( 'bumpResultVersion' )->willReturn( false );
		try {
			$this->service->save( 10, 1, 1, 'a.pdf', self::pdf(), '' );
			self::fail( 'Expected stale version' );
		} catch ( CodedException ) {
			self::assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), $this->trace->queries );
		}
		$this->approved = '2026-12-12';
		$this->expectException( CodedException::class );
		$this->service->save( 10, 1, 2, 'a.pdf', self::pdf(), '' );
	}

	public function test_teacher_view_cannot_replace_approved_scan_even_as_admin(): void {
		$this->approved = '2026-12-12';
		$this->scans->expects( self::never() )->method( 'replace' );
		$this->attempts->expects( self::never() )->method( 'bumpResultVersion' );
		$this->expectException( CodedException::class );
		$this->service->save( 10, 1, 2, 'a.pdf', self::pdf(), 'reason', true );
	}
	public function test_anonymized_guest_cannot_receive_new_scan(): void {
		$this->anonymized = true;
		$this->scans->expects( self::never() )->method( 'replace' );
		$this->expectException( CodedException::class );
		$this->service->save( 10, 1, 2, 'a.pdf', self::pdf(), '' );
	}

	#[DataProvider( 'invalidFiles' )]
	public function test_invalid_pdf_never_reaches_storage( string $name, string $content ): void {
		$this->scans->expects( self::never() )->method( 'replace' );
		$this->expectException( CodedException::class );
		$this->service->save( 10, 1, 2, $name, $content, '' );
	}

	public static function invalidFiles(): array {
		return array(
			array( 'a.pdf', '' ), array( 'a.pdf', 'HTML' ), array( 'a.php', self::pdf() ),
			array( 'a.pdf', substr( self::pdf(), 0, -10 ) ), array( 'a.pdf', self::pdf() . '<script>' ),
			array( 'a.pdf', str_repeat( 'a', ExamScanService::MAX_BYTES + 1 ) ),
		);
	}

	public function test_staff_and_published_learner_guest_access_are_independent(): void {
		$id = str_repeat( 'a', 32 );
		$file = array( 'meta' => new ExamScanDTO( 1, $id, 'a.pdf', strlen( self::pdf() ) ), 'content' => self::pdf() );
		$this->scans->expects( self::exactly( 4 ) )->method( 'read' )->willReturnCallback( static fn ( int $attemptId, string $scan ): ?array => 1 === $attemptId && $id === $scan ? $file : null );
		self::assertSame( $file, $this->service->forStaff( 10, 1, $id ) );
		self::assertNull( $this->service->forLearner( 20, 3, $id ) );
		self::assertNull( $this->service->forGuest( 7, $id ) );
		$this->approved = '2026-12-12';
		self::assertNull( $this->service->forLearner( 21, 3, $id ) );
		self::assertSame( $file, $this->service->forLearner( 20, 3, $id ) );
		self::assertSame( $file, $this->service->forGuest( 7, $id ) );
		// Старая версия файла после замены не отдаётся.
		self::assertNull( $this->service->forGuest( 7, str_repeat( 'b', 32 ) ) );
		$this->allowed = false;
		self::assertNull( $this->service->forStaff( 10, 1, $id ) );
		$this->anonymized = true;
		self::assertNull( $this->service->forGuest( 7, $id ) );
	}

	public function test_report_rechecks_membership_and_consent_without_guest_result_link(): void {
		$this->approved = '2026-12-12';
		$report = new ExamReportDTO( 12, 3, 'Отчёт', 10, 6, '2027-01-01', null, 1, '' );
		$id = str_repeat( 'a', 32 );
		$this->reports->method( 'isOpen' )->willReturn( true, true, true, false );
		$this->members->method( 'listParticipationIds' )->willReturn( array( 7 ), array(), array( 7 ) );
		$this->reports->method( 'canInclude' )->willReturn( null, 'Согласие отозвано.' );
		$file = array( 'meta' => new ExamScanDTO( 1, $id, 'a.pdf', 10 ), 'content' => 'PDF' );
		$this->scans->expects( self::once() )->method( 'read' )->with( 1, $id )->willReturn( $file );
		self::assertSame( $file, $this->service->forReport( $report, 1, $id ) );
		self::assertNull( $this->service->forReport( $report, 1, $id ) );
		self::assertNull( $this->service->forReport( $report, 1, $id ) );
		self::assertNull( $this->service->forReport( $report, 1, $id ) );
	}
}
