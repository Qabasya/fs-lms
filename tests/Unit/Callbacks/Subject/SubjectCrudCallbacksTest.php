<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Subject;

use Inc\Callbacks\Subject\SubjectCrudCallbacks;
use Inc\Contracts\LogEventDispatcherInterface;
use Inc\DTO\Subject\SubjectDTO;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Deletion\DeletionEventDispatcher;
use Inc\Services\Subject\SubjectArchiveGuard;
use PHPUnit\Framework\TestCase;

class SubjectCrudCallbacksTest extends TestCase {

	private SubjectRepository&\PHPUnit\Framework\MockObject\MockObject       $subjects;
	private DeletionEventDispatcher&\PHPUnit\Framework\MockObject\MockObject $dispatcher;
	private GroupsRepository&\PHPUnit\Framework\MockObject\MockObject        $groups;
	private SubjectArchiveGuard&\PHPUnit\Framework\MockObject\MockObject     $archiveGuard;
	private SubjectCrudCallbacks                                             $cb;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
		$GLOBALS['_fs_test_terms']['rus_ege_task_number'] = array( array( 'slug' => '1' ), array( 'slug' => '2' ) );
		$GLOBALS['_test_options'][\Inc\Enums\Settings\OptionName::Metaboxes->value]['rus_ege'][2] = 'file_answer_task';
		$this->subjects     = $this->createMock( SubjectRepository::class );
		$this->dispatcher   = $this->createMock( DeletionEventDispatcher::class );
		$this->groups       = $this->createMock( GroupsRepository::class );
		$this->archiveGuard = $this->createMock( SubjectArchiveGuard::class );
		$this->archiveGuard->method( 'activeGroups' )->willReturn( array() );
		$logEvents          = $this->createMock( LogEventDispatcherInterface::class );
		$this->cb           = new SubjectCrudCallbacks(
			$this->subjects,
			$this->dispatcher,
			$logEvents,
			$this->groups,
			$this->archiveGuard,
			$this->createMock( \Inc\Services\Subject\SubjectPagesService::class ),
			$this->createMock( \Inc\Services\Exam\ExamVariantGuard::class ),
		);
	}

	public function test_configures_exam_for_new_subject_without_code(): void {
		$this->subjects->method( 'getByKey' )->willReturn( new SubjectDTO( 'rus_ege', 'Русский язык' ) );
		$this->subjects->expects( self::once() )->method( 'save' )->with( self::callback(
			static fn ( SubjectDTO $dto ): bool => 'ege_hybrid' === $dto->examProfile['kind']
				&& array( array( 'mode' => 'text', 'max' => 1 ), array( 'mode' => 'paper', 'max' => 2 ) ) === $dto->examProfile['units']
				&& true === $dto->examProfile['enabled']
		) )->willReturn( true );
		$_POST = array(
			'key' => 'rus_ege', 'name' => 'Русский язык', 'exam_type' => 'ege', 'exam_year' => '2027',
			'exam_duration' => '210', 'exam_weights' => array( 1 => '1', 2 => '2' ), 'exam_modes' => array( 1 => 'text', 2 => 'numeric' ), 'exam_scale' => '0 30 60 100', 'exam_enabled' => '1',
		);
		$r = fs_test_capture_json( fn() => $this->cb->ajaxSaveSubjectExam() );
		self::assertTrue( $r->success );
	}

	public function test_invalid_scale_does_not_overwrite_subject(): void {
		$this->subjects->method( 'getByKey' )->willReturn( new SubjectDTO( 'rus_ege', 'Русский язык' ) );
		$this->subjects->expects( self::never() )->method( 'save' );
		$_POST = array(
			'key' => 'rus_ege', 'name' => 'Русский язык', 'exam_type' => 'ege', 'exam_year' => '2027',
			'exam_duration' => '210', 'exam_weights' => array( 1 => '1', 2 => '1' ), 'exam_modes' => array( 1 => 'text' ), 'exam_scale' => '0 100',
		);
		$r = fs_test_capture_json( fn() => $this->cb->ajaxSaveSubjectExam() );
		self::assertFalse( $r->success );
	}

	public function test_delete_blocked_when_subject_has_groups(): void {
		$this->subjects->method( 'getByKey' )->willReturn( new SubjectDTO( 'math', 'Математика' ) );
		$this->groups->method( 'findBySubjectKey' )->willReturn( array( (object) array( 'id' => 1 ), (object) array( 'id' => 2 ) ) );
		$this->dispatcher->expects( $this->never() )->method( 'dispatch' );
		$_POST = array( 'key' => 'math' );

		$r = fs_test_capture_json( fn() => $this->cb->ajaxDeleteSubject() );

		self::assertFalse( $r->success );
		self::assertStringContainsString( 'группы', $r->payload );
	}

	public function test_delete_proceeds_when_no_groups(): void {
		$this->subjects->method( 'getByKey' )->willReturn( new SubjectDTO( 'math', 'Математика' ) );
		$this->groups->method( 'findBySubjectKey' )->willReturn( array() );
		$this->dispatcher->expects( $this->once() )->method( 'dispatch' );
		$_POST = array( 'key' => 'math' );

		$r = fs_test_capture_json( fn() => $this->cb->ajaxDeleteSubject() );

		self::assertTrue( $r->success );
	}

	public function test_force_delete_proceeds_with_groups(): void {
		$this->subjects->method( 'getByKey' )->willReturn( new SubjectDTO( 'math', 'Математика' ) );
		$this->groups->method( 'findBySubjectKey' )->willReturn( array( (object) array( 'id' => 1 ), (object) array( 'id' => 2 ) ) );
		$this->dispatcher->expects( $this->once() )->method( 'dispatch' );
		$_POST = array( 'key' => 'math', 'force' => 1 );

		$r = fs_test_capture_json( fn() => $this->cb->ajaxDeleteSubject() );

		self::assertTrue( $r->success );
	}

	public function test_toggle_archive_flips_and_persists(): void {
		$this->subjects->method( 'getByKey' )->willReturn( new SubjectDTO( 'math', 'Математика', false ) );
		$this->subjects->expects( $this->once() )->method( 'setArchived' )->with( 'math', true )->willReturn( true );
		$_POST = array( 'key' => 'math' );

		$r = fs_test_capture_json( fn() => $this->cb->ajaxToggleSubjectArchive() );

		self::assertTrue( $r->success );
		self::assertTrue( $r->payload['archived'] );
	}

	public function test_archive_blocked_when_active_groups_in_current_period(): void {
		$subjects = $this->createMock( SubjectRepository::class );
		$subjects->method( 'getByKey' )->willReturn( new SubjectDTO( 'math', 'Математика', false ) );
		$subjects->expects( $this->never() )->method( 'setArchived' );

		$guard = $this->createMock( SubjectArchiveGuard::class );
		$guard->method( 'activeGroups' )->willReturn( array( (object) array( 'id' => 1, 'name' => 'М-101' ) ) );

		$logEvents = $this->createMock( LogEventDispatcherInterface::class );
		$cb        = new SubjectCrudCallbacks(
			$subjects,
			$this->dispatcher,
			$logEvents,
			$this->groups,
			$guard,
			$this->createMock( \Inc\Services\Subject\SubjectPagesService::class ),
			$this->createMock( \Inc\Services\Exam\ExamVariantGuard::class ),
		);
		$_POST     = array( 'key' => 'math' );

		$r = fs_test_capture_json( fn() => $cb->ajaxToggleSubjectArchive() );

		self::assertFalse( $r->success );
		self::assertStringContainsString( 'активные группы', $r->payload );
	}

	public function test_subject_with_frozen_variant_cannot_be_deleted(): void {
		$this->subjects->method( 'getByKey' )->willReturn( new SubjectDTO( 'inf_ege', 'Информатика' ) );
		$this->groups->method( 'findBySubjectKey' )->willReturn( array() );
		$guard = $this->createMock( \Inc\Services\Exam\ExamVariantGuard::class );
		$guard->method( 'eventsFreezingSubject' )->willReturn( array( 'Пробный ЕГЭ' ) );
		$cb = new SubjectCrudCallbacks( $this->subjects, $this->dispatcher, $this->createMock( LogEventDispatcherInterface::class ), $this->groups, $this->archiveGuard, $this->createMock( \Inc\Services\Subject\SubjectPagesService::class ), $guard );
		$this->dispatcher->expects( $this->never() )->method( 'dispatch' );
		$_POST = array( 'key' => 'inf_ege', 'force' => '1' );

		$r = fs_test_capture_json( fn() => $cb->ajaxDeleteSubject() );

		self::assertFalse( $r->success );
		self::assertStringContainsString( 'Пробный ЕГЭ', (string) $r->payload );
	}
	public function test_force_cannot_delete_subject_with_service_group_after_ordinary_group(): void {
		$this->subjects->method( 'getByKey' )->willReturn( new SubjectDTO( 'math', 'Математика' ) );
		$this->groups->method( 'findBySubjectKey' )->willReturn( array( (object) array( 'id' => 1 ), (object) array( 'id' => 27, 'self_paced_course_id' => 15 ) ) );
		$this->dispatcher->expects( self::never() )->method( 'dispatch' );
		$_POST = array( 'key' => 'math', 'force' => '1' );
		$response = fs_test_capture_json( fn() => $this->cb->ajaxDeleteSubject() );
		self::assertFalse( $response->success );
		self::assertStringContainsString( 'историю прохождения', $response->payload );
	}

}
