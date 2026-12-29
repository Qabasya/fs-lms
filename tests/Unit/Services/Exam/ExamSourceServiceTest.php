<?php

declare( strict_types=1 );

namespace Tests\Unit\Services\Exam;

use Inc\Contracts\ClockInterface;
use Inc\Contracts\LogEventDispatcherInterface;
use Inc\DTO\Assessment\AssessmentDTO;
use Inc\DTO\Exam\ExamFormatDTO;
use Inc\DTO\Exam\ExamSourceDTO;
use Inc\DTO\Log\Events\EntityChangedEvent;
use Inc\Enums\Assessment\AssessmentKind;
use Inc\Enums\Assessment\ScoringPolicy;
use Inc\Enums\Exam\ExamDirection;
use Inc\Enums\Exam\ExamTokenPurpose;
use Inc\Enums\Log\EntityType;
use Inc\Enums\Log\ErrorCode;
use Inc\Enums\Log\LogEvent;
use Inc\Enums\Log\OperationType;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Repositories\WPDBRepositories\ExamEventRepository;
use Inc\Repositories\WPDBRepositories\ExamGuestApplicationRepository;
use Inc\Repositories\WPDBRepositories\ExamSourceRepository;
use Inc\Services\Exam\ExamAccessGuard;
use Inc\Services\Exam\ExamAccessTokenService;
use Inc\Services\Exam\ExamFormatRegistry;
use Inc\Services\Exam\ExamSourceService;
use Inc\Services\Exam\ExamTime;
use Inc\Shared\CodedException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\ExamFixtures;

/**
 * Источники приглашений: класс строго соответствует направлению проведения, ссылка выдаётся один раз, перевыпуск заменяет ключ.
 * Открытый ключ существует только в ответе выдачи и перевыпуска.
 */
#[AllowMockObjectsWithoutExpectations]
class ExamSourceServiceTest extends TestCase {

	use ExamFixtures;

	private const ACTOR  = 10;
	private const EVENT  = 3;
	private const SOURCE = 14;
	private const KEY    = 'a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4';

	private ExamSourceRepository&MockObject $sources;

	/** @var array<string, mixed> Поля, которыми переопределяется источник, прочитанный под блокировкой. */
	private array $lockedOverride = array();
	private ExamEventRepository&MockObject $events;
	private ExamGuestApplicationRepository&MockObject $applications;
	private ExamAccessGuard&MockObject $guard;
	private ExamAccessTokenService&MockObject $tokens;
	private LogEventDispatcherInterface&MockObject $log;
	private ExamSourceService $service;
	private \Inc\Services\Exam\GuestSessionService&\PHPUnit\Framework\MockObject\MockObject $guestSessions;
	private \Inc\Repositories\WPDBRepositories\ExamSessionRepository&\PHPUnit\Framework\MockObject\MockObject $sessions;
	private object $db;
	private \wpdb $originalWpdb;

	/** @var list<array{id: int, data: array<string, mixed>, version: int}> */
	private array $updates = array();
	/** @var array<string, mixed> */
	private array $inserted = array();
	private AssessmentKind $kind = AssessmentKind::EgeComputer;
	private ExamDirection $direction = ExamDirection::Ege;
	private ?int $defaultAssessment = 500;

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['_fs_test_timezone'] = 'Europe/Moscow';
		$this->originalWpdb           = $GLOBALS['wpdb'];
		$this->db                     = new class() extends \wpdb {
			/** @var string[] */
			public array $log = array();

			public function query( string $sql ): bool|int {
				$this->log[] = $sql;
				return 1;
			}
		};
		$GLOBALS['wpdb'] = $this->db;

		$this->sources      = $this->createMock( ExamSourceRepository::class );
		$this->events       = $this->createMock( ExamEventRepository::class );
		$this->applications = $this->createMock( ExamGuestApplicationRepository::class );
		$this->guard        = $this->createMock( ExamAccessGuard::class );
		$this->tokens       = $this->createMock( ExamAccessTokenService::class );
		$this->guestSessions = $this->createMock( \Inc\Services\Exam\GuestSessionService::class );
		$this->sessions      = $this->createMock( \Inc\Repositories\WPDBRepositories\ExamSessionRepository::class );
		$this->log          = $this->createMock( LogEventDispatcherInterface::class );

		$this->guard->method( 'canManageEventGuests' )->willReturn( true );
		$this->events->method( 'find' )->willReturnCallback( fn () => $this->examEvent( array(
			'status' => 'published', 'guest_registration_enabled' => '1', 'default_assessment_id' => null === $this->defaultAssessment ? null : (string) $this->defaultAssessment,
			'registration_closes_at' => '2026-03-09 15:00:00',
		) ) );
		$this->sources->method( 'find' )->willReturnCallback( fn (): ExamSourceDTO => $this->source() );
		$this->sources->method( 'findForUpdate' )->willReturnCallback( function (): ExamSourceDTO {
			$this->db->log[] = 'source-lock';
			return $this->source( $this->lockedOverride );
		} );
		$this->sources->method( 'insert' )->willReturnCallback( function ( array $row ): int {
			$this->inserted = $row;
			return self::SOURCE;
		} );
		$this->sources->method( 'update' )->willReturnCallback( function ( int $id, array $data, int $version ): bool {
			$this->updates[] = array( 'id' => $id, 'data' => $data, 'version' => $version );
			return true;
		} );

		$this->service = $this->makeService();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		unset( $GLOBALS['_fs_test_timezone'] );
		parent::tearDown();
	}

	private function makeService( ?ExamAccessGuard $guard = null ): ExamSourceService {
		$clock = $this->createMock( ClockInterface::class );
		$clock->method( 'now' )->willReturnCallback( static fn ( string $type = 'mysql', bool $gmt = false ): string => $gmt ? '2026-03-01 07:00:00' : '2026-03-01 10:00:00' );

		$assessments = $this->createMock( AssessmentManager::class );
		$assessments->method( 'get' )->willReturnCallback( fn (): AssessmentDTO => new AssessmentDTO(
			id: 500, subjectKey: 'inf_ege', title: 'Вариант', taskIds: array(), timeLimit: 235, attemptsAllowed: 1, passScore: 0.0,
			scoringPolicy: ScoringPolicy::Highest, status: 'publish', kind: $this->kind, taskPoints: array(), scoreMap: array()
		) );
		$formats = $this->createMock( ExamFormatRegistry::class );
		$formats->method( 'for' )->willReturnCallback( fn (): ExamFormatDTO => new ExamFormatDTO(
			kind: $this->kind, direction: $this->direction, unitCount: 27, primaryMax: 29, secondaryMax: 100, gradeMax: 0, durationMinutes: 235, scale: array(), unitMaxScores: array()
		) );

		return new ExamSourceService(
			$this->sources, $this->events, $this->applications, $guard ?? $this->guard, $this->tokens, $formats, $assessments, $this->log, new ExamTime( $clock ), $this->guestSessions, $this->sessions, $this->createMock( \Inc\Services\Email\EmailService::class )
		);
	}

	/** @param array<string, mixed> $override */
	private function source( array $override = array() ): ExamSourceDTO {
		return ExamSourceDTO::fromArray( array_merge( array(
			'id' => (string) self::SOURCE, 'event_id' => (string) self::EVENT, 'school_key' => null, 'school_name' => 'Школа 5', 'school_name_normalized' => 'школа 5',
			'grade' => '11', 'teacher_name' => 'Иванова И. И.', 'label' => 'Школа 5, 11 класс', 'is_active' => '1', 'key_generation' => '0', 'key_revoked_at' => null,
			'created_by_user_id' => '10', 'version' => '2', 'created_at' => '2026-02-20 10:00:00', 'updated_at' => '2026-02-20 10:00:00',
		), $override ) );
	}

	/** @return array<string, mixed> */
	private function input( array $override = array() ): array {
		return array_merge( array( 'school_name' => '  Школа   5 ', 'teacher_name' => 'Иванова И. И.', 'grade' => 11 ), $override );
	}

	private function assertRefusal( ErrorCode $code, callable $call, ?string $message = null ): void {
		try {
			$call();
			self::fail( 'Ожидался отказ.' );
		} catch ( CodedException $e ) {
			self::assertSame( $code, $e->errorCode );
			if ( null !== $message ) {
				self::assertSame( $message, $e->getMessage() );
			}
		}
	}

	// ---- создание и правка ---------------------------------------------------------------------------------------------------------

	public function test_save_creates_source_with_normalized_school_and_audit_event(): void {
		$events = array();
		$this->log->method( 'dispatch' )->willReturnCallback(
			static function ( LogEvent $event, EntityChangedEvent $e ) use ( &$events ): void {
				$events[] = array( $event, $e );
			}
		);
		// Ссылка выдаётся сразу при создании: отдельного шага «Создать ссылку» нет.
		$this->tokens->expects( self::once() )->method( 'issue' )->willReturn( 'k7m2qx' );

		$this->service->save( self::ACTOR, self::EVENT, $this->input(), null, null );

		self::assertSame( LogEvent::ExamSourceCreated, $events[0][0] );
		self::assertTrue( OperationType::Create === $events[0][1]->operation && EntityType::ExamSource === $events[0][1]->entityType && self::SOURCE === $events[0][1]->entityId && self::ACTOR === $events[0][1]->actorUserId );
		self::assertSame( LogEvent::ExamSourceUpdated, $events[1][0], 'Выдача ссылки пишется отдельным событием.' );

		self::assertSame( 'Школа 5', $this->inserted['school_name'], 'Края обрезаны, пробелы схлопнуты.' );
		self::assertSame( 'школа 5', $this->inserted['school_name_normalized'] );
		self::assertSame( 11, $this->inserted['grade'] );
		self::assertSame( self::ACTOR, $this->inserted['created_by_user_id'] );
		self::assertSame( self::EVENT, $this->inserted['event_id'] );
	}

	public function test_save_stores_link_discount_only_when_given(): void {
		$this->service->save( self::ACTOR, self::EVENT, $this->input( array( 'discount_percent' => 100 ) ), null, null );
		self::assertSame( 100, $this->inserted['discount_percent'] );

		$this->inserted = array();
		$this->service->save( self::ACTOR, self::EVENT, $this->input( array( 'discount_percent' => 25 ) ), null, null );
		self::assertSame( 25, $this->inserted['discount_percent'] );

		$this->inserted = array();
		$this->service->save( self::ACTOR, self::EVENT, $this->input(), null, null );
		self::assertArrayNotHasKey( 'discount_percent', $this->inserted, 'Без поля колонка остаётся со значением по умолчанию (полная цена).' );
	}

	public function test_save_stores_only_own_sessions_and_empty_list_clears_restriction(): void {
		$this->sessions->method( 'findByEvent' )->willReturn( array( (object) array( 'id' => 5 ), (object) array( 'id' => 7 ) ) );

		$this->service->save( self::ACTOR, self::EVENT, $this->input( array( 'session_ids' => array( 7, 5, 99, 7 ) ) ), null, null );
		self::assertSame( '[5,7]', $this->inserted['session_ids'], 'Чужие сеансы отброшены, повторы убраны, порядок по возрастанию.' );

		$this->inserted = array();
		$this->service->save( self::ACTOR, self::EVENT, $this->input( array( 'session_ids' => array() ) ), null, null );
		self::assertNull( $this->inserted['session_ids'], 'Пустой выбор — ограничения нет.' );

		$this->inserted = array();
		$this->service->save( self::ACTOR, self::EVENT, $this->input(), null, null );
		self::assertArrayNotHasKey( 'session_ids', $this->inserted, 'Без поля ограничение не меняется.' );
	}

	public function test_dto_allows_any_session_without_restriction_and_only_listed_with_it(): void {
		self::assertTrue( $this->source()->allowsSession( 12 ) );

		$limited = $this->source( array( 'session_ids' => '[5,7]' ) );
		self::assertTrue( $limited->allowsSession( 7 ) );
		self::assertFalse( $limited->allowsSession( 6 ) );
	}

	public function test_save_rejects_discount_outside_steps(): void {
		foreach ( array( 5, 30, 101, -10 ) as $bad ) {
			try {
				$this->service->save( self::ACTOR, self::EVENT, $this->input( array( 'discount_percent' => $bad ) ), null, null );
				self::fail( "Скидка {$bad}% должна отклоняться." );
			} catch ( CodedException $e ) {
				self::assertSame( ErrorCode::ExamInput, $e->errorCode );
			}
		}
		self::assertSame( array(), $this->inserted );
	}

	public function test_save_keeps_school_key_when_given(): void {
		$this->service->save( self::ACTOR, self::EVENT, $this->input( array( 'school_key' => 'school-1a2b3c4d' ) ), null, null );

		self::assertSame( 'school-1a2b3c4d', $this->inserted['school_key'] );
	}

	public function test_free_text_school_has_null_key(): void {
		$this->service->save( self::ACTOR, self::EVENT, $this->input( array( 'school_key' => '' ) ), null, null );

		self::assertArrayHasKey( 'school_key', $this->inserted );
		self::assertNull( $this->inserted['school_key'] );
	}

	public function test_malformed_school_key_is_refused(): void {
		$this->assertRefusal( ErrorCode::ExamInput, fn () => $this->service->save( self::ACTOR, self::EVENT, $this->input( array( 'school_key' => 'Школа 5!' ) ), null, null ), 'Некорректный ключ школы.' );
	}

	public function test_grade_must_match_event_direction(): void {
		// Проведение ЕГЭ (11 класс): источник 9 класса отклоняется.
		$this->assertRefusal( ErrorCode::ExamInput, fn () => $this->service->save( self::ACTOR, self::EVENT, $this->input( array( 'grade' => 9 ) ), null, null ), 'Класс не соответствует направлению проведения.' );
		self::assertSame( array(), $this->inserted );
	}

	public function test_oge_event_takes_grade_nine(): void {
		$this->kind      = AssessmentKind::OgeComputer;
		$this->direction = ExamDirection::Oge;

		$this->service->save( self::ACTOR, self::EVENT, $this->input( array( 'grade' => 9 ) ), null, null );
		self::assertSame( 9, $this->inserted['grade'] );

		$this->assertRefusal( ErrorCode::ExamInput, fn () => $this->service->save( self::ACTOR, self::EVENT, $this->input( array( 'grade' => 11 ) ), null, null ), 'Класс не соответствует направлению проведения.' );
	}

	public function test_grade_other_than_9_or_11_rejected(): void {
		foreach ( array( 0, 8, 10, 12 ) as $grade ) {
			$this->assertRefusal( ErrorCode::ExamInput, fn () => $this->service->save( self::ACTOR, self::EVENT, $this->input( array( 'grade' => $grade ) ), null, null ), 'Класс — 9 или 11.' );
		}
	}

	public function test_school_and_teacher_are_required(): void {
		$this->assertRefusal( ErrorCode::ExamInput, fn () => $this->service->save( self::ACTOR, self::EVENT, $this->input( array( 'school_name' => '  ' ) ), null, null ), 'Укажите школу.' );
		$this->assertRefusal( ErrorCode::ExamInput, fn () => $this->service->save( self::ACTOR, self::EVENT, $this->input( array( 'teacher_name' => '' ) ), null, null ), 'Укажите ФИО преподавателя.' );
	}

	public function test_event_without_main_variant_cannot_get_a_source(): void {
		$this->defaultAssessment = null;

		$this->assertRefusal( ErrorCode::ExamInput, fn () => $this->service->save( self::ACTOR, self::EVENT, $this->input(), null, null ), 'Выберите основной вариант проведения: от него зависит класс.' );
	}

	public function test_editing_source_does_not_touch_existing_applications(): void {
		$this->applications->expects( self::never() )->method( 'update' );
		$this->applications->expects( self::never() )->method( 'insert' );

		$this->service->save( self::ACTOR, self::EVENT, $this->input( array( 'teacher_name' => 'Петрова П. П.' ) ), self::SOURCE, 2 );

		self::assertSame( 'Петрова П. П.', $this->updates[0]['data']['teacher_name'] );
		self::assertSame( 2, $this->updates[0]['version'] );
	}

	public function test_edit_with_stale_version_fails(): void {
		$this->assertRefusal( ErrorCode::ExamStale, fn () => $this->service->save( self::ACTOR, self::EVENT, $this->input(), self::SOURCE, 1 ) );
		self::assertSame( array(), $this->updates );
	}

	public function test_edit_without_version_fails_as_stale(): void {
		$this->assertRefusal( ErrorCode::ExamStale, fn () => $this->service->save( self::ACTOR, self::EVENT, $this->input(), self::SOURCE, null ) );
	}

	public function test_source_of_another_event_cannot_be_edited_through_this_one(): void {
		$sources = $this->createMock( ExamSourceRepository::class );
		$sources->method( 'findForUpdate' )->willReturn( $this->source( array( 'event_id' => '99' ) ) );
		$this->sources = $sources;

		$this->assertRefusal( ErrorCode::ExamAccess, fn () => $this->makeService()->save( self::ACTOR, self::EVENT, $this->input(), self::SOURCE, 2 ) );
	}

	// ---- ссылки --------------------------------------------------------------------------------------------------------------------

	public function test_issue_link_returns_url_with_key_and_bumps_generation(): void {
		$this->tokens->method( 'hasActive' )->willReturn( false );
		$this->tokens->expects( self::once() )->method( 'issue' )->with( ExamTokenPurpose::Invitation, self::SOURCE, self::ACTOR, '2026-03-09 15:00:00' )->willReturn( self::KEY );
		$this->sources->expects( self::once() )->method( 'bumpGeneration' )->with( self::SOURCE )->willReturn( 1 );
		$this->sources->expects( self::once() )->method( 'setKeyRevokedAt' )->with( self::SOURCE, null );

		$url = $this->service->issueLink( self::ACTOR, self::SOURCE );

		self::assertSame( 'http://example.com/exam-signup/?k=' . self::KEY, $url );
		self::assertSame( array( 'START TRANSACTION', 'source-lock', 'COMMIT' ), $this->db->log );
	}

	public function test_issue_link_twice_is_rejected_use_reissue(): void {
		$this->tokens->method( 'hasActive' )->willReturn( true );
		$this->tokens->expects( self::never() )->method( 'issue' );
		$this->sources->expects( self::never() )->method( 'bumpGeneration' );

		$this->assertRefusal( ErrorCode::ExamState, fn () => $this->service->issueLink( self::ACTOR, self::SOURCE ), 'Ссылка уже создана: чтобы заменить её, перевыпустите.' );
	}

	public function test_reissue_revokes_old_key_and_writes_audit_event(): void {
		// Прежний ключ отзывается внутри issue(); поколение растёт; отметка отзыва снимается.
		$this->tokens->expects( self::once() )->method( 'issue' )->willReturn( self::KEY );
		$this->sources->expects( self::once() )->method( 'bumpGeneration' )->with( self::SOURCE );
		$this->sources->expects( self::once() )->method( 'setKeyRevokedAt' )->with( self::SOURCE, null );
		$this->log->expects( self::once() )->method( 'dispatch' )->with(
			LogEvent::ExamSourceUpdated,
			self::callback( static fn ( EntityChangedEvent $e ): bool => self::ACTOR === $e->actorUserId && self::SOURCE === $e->entityId && str_contains( (string) $e->oldLabel, 'перевыпущена' ) )
		);

		$url = $this->service->reissueLink( self::ACTOR, self::SOURCE );

		self::assertStringContainsString( '?k=' . self::KEY, $url );
	}

	public function test_audit_event_never_contains_the_key(): void {
		$captured = null;
		$this->tokens->method( 'issue' )->willReturn( self::KEY );
		$this->log->method( 'dispatch' )->willReturnCallback( function ( LogEvent $event, EntityChangedEvent $payload ) use ( &$captured ): void {
			$captured = $payload;
		} );

		$this->service->reissueLink( self::ACTOR, self::SOURCE );

		self::assertNotNull( $captured );
		self::assertStringNotContainsString( self::KEY, (string) json_encode( (array) $captured ) );
	}

	public function test_revoke_sets_key_revoked_at(): void {
		$this->tokens->expects( self::once() )->method( 'revoke' )->with( ExamTokenPurpose::Invitation, self::SOURCE )->willReturn( 1 );
		$this->sources->expects( self::once() )->method( 'setKeyRevokedAt' )->with( self::SOURCE, '2026-03-01 07:00:00' );
		$this->tokens->expects( self::never() )->method( 'issue' );
		$this->applications->expects( self::never() )->method( 'update' );

		$this->service->revokeLink( self::ACTOR, self::SOURCE );
	}

	public function test_delete_removes_source_and_revokes_its_link_without_prior_revoke(): void {
		$this->sources->method( 'hasLiveReferences' )->willReturn( false );
		$this->tokens->expects( self::once() )->method( 'revoke' )->with( ExamTokenPurpose::Invitation, self::SOURCE );
		$this->guestSessions->expects( self::once() )->method( 'revokeBySource' )->with( self::SOURCE );
		$this->sources->expects( self::once() )->method( 'delete' )->with( self::SOURCE );

		$this->service->deleteSource( self::ACTOR, self::SOURCE );
	}

	public function test_delete_is_refused_when_source_has_live_applications_or_records(): void {
		$this->sources->method( 'hasLiveReferences' )->willReturn( true );
		$this->sources->expects( self::never() )->method( 'delete' );

		$this->expectException( \Inc\Shared\CodedException::class );
		$this->service->deleteSource( self::ACTOR, self::SOURCE );
	}

	public function test_set_active_updates_flag_under_lock(): void {
		$this->service->setActive( self::ACTOR, self::SOURCE, false );

		self::assertSame( array( 'is_active' => 0 ), $this->updates[0]['data'] );
		self::assertSame( 2, $this->updates[0]['version'] );
	}

	public function test_set_active_to_same_value_writes_nothing_but_audit(): void {
		$this->service->setActive( self::ACTOR, self::SOURCE, true );

		self::assertSame( array(), $this->updates );
	}

	// ---- права ---------------------------------------------------------------------------------------------------------------------

	public function test_requires_manage_exam_guests_and_event_scope(): void {
		$guard = $this->createMock( ExamAccessGuard::class );
		$guard->method( 'canManageEventGuests' )->willReturn( false );
		$this->sources->expects( self::never() )->method( 'insert' );
		$this->tokens->expects( self::never() )->method( 'issue' );
		$service = $this->makeService( $guard );

		$this->assertRefusal( ErrorCode::ExamAccess, fn () => $service->save( 99, self::EVENT, $this->input(), null, null ) );
		$this->assertRefusal( ErrorCode::ExamAccess, fn () => $service->list( 99, self::EVENT ) );
		$this->assertRefusal( ErrorCode::ExamAccess, fn () => $service->issueLink( 99, self::SOURCE ) );
		$this->assertRefusal( ErrorCode::ExamAccess, fn () => $service->reissueLink( 99, self::SOURCE ) );
		$this->assertRefusal( ErrorCode::ExamAccess, fn () => $service->revokeLink( 99, self::SOURCE ) );
		$this->assertRefusal( ErrorCode::ExamAccess, fn () => $service->setActive( 99, self::SOURCE, false ) );
	}

	public function test_unknown_source_is_refused(): void {
		$sources = $this->createMock( ExamSourceRepository::class );
		$sources->method( 'find' )->willReturn( null );
		$this->sources = $sources;

		$this->assertRefusal( ErrorCode::ExamAccess, fn () => $this->makeService()->issueLink( self::ACTOR, 404 ), 'Источник не найден.' );
	}

	// ---- список --------------------------------------------------------------------------------------------------------------------

	public function test_list_has_no_hash_and_reports_link_state_with_stored_url(): void {
		$this->sources->method( 'listByEvent' )->willReturn( array( $this->source( array( 'key_generation' => '3' ) ) ) );
		$this->tokens->method( 'hasActive' )->willReturn( true );
		$this->tokens->method( 'invitationKey' )->willReturn( 'k7m2qx' );
		$this->applications->method( 'countHeldBySource' )->with( self::SOURCE )->willReturn( 2 );

		$rows = $this->service->list( self::ACTOR, self::EVENT );

		self::assertSame( array( 'id', 'school_name', 'school_key', 'teacher_name', 'teacher_email', 'invitation_mail', 'grade', 'is_active', 'discount_percent', 'revoked', 'has_link', 'url', 'generation', 'active_holds', 'registered', 'session_ids', 'version' ), array_keys( $rows[0] ) );
		self::assertStringEndsWith( '?k=k7m2qx', $rows[0]['url'], 'Ссылка для копирования собирается из сохранённого ключа; хеша в ответе нет.' );
		self::assertSame( '', $rows[0]['teacher_email'] );
		self::assertSame( array( 'status' => 'unsent', 'at' => null ), $rows[0]['invitation_mail'] );
		self::assertTrue( $rows[0]['has_link'] );
		self::assertSame( 3, $rows[0]['generation'] );
		self::assertSame( 2, $rows[0]['active_holds'] );
	}

	// ---- открытая запись ----------------------------------------------------------------------------------------------------------

	public function test_list_hides_public_source(): void {
		$this->sources->method( 'listByEvent' )->willReturn( array( $this->source(), $this->source( array( 'id' => '15', 'school_key' => 'public' ) ) ) );

		self::assertCount( 1, $this->service->list( self::ACTOR, self::EVENT ) );
	}

	public function test_enabling_public_registration_creates_service_source_and_key(): void {
		$this->sources->method( 'findPublicByEvent' )->willReturn( null );
		$this->tokens->expects( self::once() )->method( 'issue' )->with( ExamTokenPurpose::Invitation, self::SOURCE, self::ACTOR );

		$state = $this->service->setPublicRegistration( self::ACTOR, self::EVENT, true );

		self::assertSame( 'public', $this->inserted['school_key'] );
		self::assertSame( 11, $this->inserted['grade'], 'Класс — по направлению основного варианта (ЕГЭ).' );
		self::assertSame( 'Открытая запись', $this->inserted['school_name'] );
		self::assertArrayHasKey( 'url', $state );
	}

	public function test_disabling_public_registration_switches_source_off(): void {
		$this->sources->method( 'findPublicByEvent' )->willReturn( $this->source( array( 'school_key' => 'public' ) ) );
		$this->tokens->expects( self::never() )->method( 'issue' );

		$this->service->setPublicRegistration( self::ACTOR, self::EVENT, false );

		self::assertSame( array( 'is_active' => 0 ), $this->updates[0]['data'] );
	}

	public function test_public_source_has_no_link_actions(): void {
		$this->sources = $this->createMock( ExamSourceRepository::class );
		$this->sources->method( 'find' )->willReturn( $this->source( array( 'school_key' => 'public' ) ) );
		$this->service = $this->makeService();

		$this->assertRefusal( ErrorCode::ExamState, fn () => $this->service->reissueLink( self::ACTOR, self::SOURCE ) );
		$this->assertRefusal( ErrorCode::ExamState, fn () => $this->service->setActive( self::ACTOR, self::SOURCE, false ) );
	}
}
