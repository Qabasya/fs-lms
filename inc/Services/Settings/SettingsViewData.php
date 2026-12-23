<?php

declare( strict_types=1 );

namespace Inc\Services\Settings;

use Inc\Enums\Course\WeekDay;
use Inc\Enums\Course\WorkType;
use Inc\Enums\Assessment\AssessmentKind;
use Inc\DTO\Settings\AcademicPeriodDTO;
use Inc\Enums\Settings\AvatarEntity;
use Inc\Enums\Settings\DirectoryCard;
use Inc\Enums\Settings\SubjectColor;
use Inc\Enums\Email\EmailTemplateType;
use Inc\Enums\Import\ImportColumn;
use Inc\Enums\Import\ImportMode;
use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\AjaxHook;
use Inc\Enums\Wp\Nonce;
use Inc\Managers\Woo\WooCommerceManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\OptionsRepositories\AcademicPeriodRepository;
use Inc\Repositories\OptionsRepositories\ConsentDefinitionsRepository;
use Inc\Repositories\OptionsRepositories\EmailTemplatesRepository;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\RoomRepository;
use Inc\Services\Exam\ExamLaunchChecklist;
use Inc\Services\Exam\SubjectExamProfileService;
use Inc\Services\Shared\AvatarService;
use Inc\Services\Shared\PluginConfig;
use Inc\Services\Subject\PostTypeResolver;

final class SettingsViewData {

	public function __construct(
		private readonly SubjectRepository $subjects,
		private readonly AcademicPeriodRepository $periods,
		private readonly GroupsRepository $groups,
		private readonly RoomRepository $rooms,
		private readonly AvatarService $avatars,
		private readonly EmailTemplatesRepository $emailTemplates,
		private readonly ConsentDefinitionsRepository $consentDefinitions,
		private readonly PluginConfig $config,
		private readonly WooCommerceManager $woo,
		private readonly ExamLaunchChecklist $examChecklist,
		private readonly PostManager $posts,
		private readonly SubjectExamProfileService $examProfiles,
		private readonly RankingSettingsViewService $rankingView,
	) {}

	public function load( string $tab, string $subjectView = 'active' ): array {
		return match ( $tab ) {
			'tab-1' => $this->subjectRows( $subjectView ),
			'tab-3' => $this->periodRows(),
			'tab-rooms' => $this->roomRows() + array( 'active_subjects' => $this->subjects->readActive() ),
			'tab-avatars' => array( 'avatar_rows' => $this->avatarRows() ),
			'tab-4' => $this->emailRows(),
			'tab-5' => array( 'consent_definitions' => $this->consentDefinitions->readAll() ),
			'tab-6' => array( 'subjects' => $this->subjects->readAll(), 'academic_periods' => $this->periods->readAll() ),
			'tab-exams' => array(
				'subjects'        => $this->subjects->readAll(),
				'config'          => array( 'exams' => $this->config->examViewState() ),
				'exam_products'   => $this->woo->virtualProducts(),
				'exam_woo_active' => $this->woo->isActive(),
				'exam_checklist'  => $this->examChecklist->check(),
			),
			'tab-7' => array( 'subjects' => $this->subjects->readAll(), 'config' => $this->config->viewState() ),
			default => array(),
		};
	}

	/** The SPA receives only the exam configuration, never the unrelated config fields. */
	public function examSettings(): array {
		$data = $this->load( 'tab-exams' );
		$profiles = array();
		$subjects = array();
		foreach ( $data['subjects'] as $subject ) {
			$subjects[] = array( 'key' => $subject->key, 'name' => $subject->name );
			if ( $subject->archived ) {
				continue;
			}
			$default = $this->examProfiles->defaults( $subject->key );
			$profile = $subject->examProfile ?? $default;
			$options = array( '' => 'Без экзамена', 'ege' => 'ЕГЭ', 'oge' => 'ОГЭ' );
			if ( 'computer' === $this->examProfiles->form( $default )['type'] ) {
				$options['computer'] = AssessmentKind::from( $default['kind'] )->publicLabel() . ' · компьютерный';
			}
			$profiles[] = array(
				'key' => $subject->key, 'name' => $subject->name,
				'options' => (object) $options,
				'fields' => $this->examProfiles->form( $profile ),
				'rows' => (object) $this->examProfiles->rows( $subject->key, $profile ),
			);
		}
		return array(
			'subjects' => $subjects, 'profiles' => $profiles,
			'exams' => $data['config']['exams'], 'products' => $data['exam_products'],
			'woo' => $data['exam_woo_active'], 'checklist' => $data['exam_checklist'],
			'editProfiles' => current_user_can( Capability::ManageSubjects->value ) ? array(
				'nonce' => Nonce::Subject->create(), 'actions' => array( 'save' => AjaxHook::SaveSubjectExam->jsAction() ),
			) : null,
			'editConfig' => current_user_can( Capability::Admin->value ) ? array(
				'nonce' => Nonce::Config->create(), 'actions' => array( 'save' => AjaxHook::SaveConfig->jsAction() ),
			) : null,
		);
	}

	public function coreConfigSettings(): array {
		return $this->config->coreViewState() + array(
			'edit' => current_user_can( Capability::Admin->value ) ? array(
				'nonce' => Nonce::Config->create(), 'actions' => array( 'save' => AjaxHook::SaveConfig->jsAction(), 'generate' => AjaxHook::GenerateKey->jsAction() ),
			) : null,
		);
	}

	public function consultationSettings(): array {
		return array(
			'consultation_url' => $this->config->consultationUrl(),
			'edit' => current_user_can( Capability::Admin->value ) ? array(
				'nonce' => Nonce::Config->create(), 'actions' => array( 'save' => AjaxHook::SaveConfig->jsAction() ),
			) : null,
		);
	}

	public function rankingSettings(): array {
		$view = $this->rankingView->build();
		$subjectRow = static fn( $subject ): array => array( 'key' => $subject->key, 'name' => $subject->name, 'archived' => $subject->archived );
		return array(
			'subject_settings' => $view['subject_settings'],
			'fields' => WorkType::options() + array( 'assessment' => 'Экзамены и контрольные', 'attendance_bonus' => 'Бонус за серию посещений', 'attendance_streak_length' => 'Занятий подряд для бонуса' ),
			'weights' => $this->config->rankingSettings(),
			'subjects' => array_values( array_map( $subjectRow, $view['subjects'] ) ),
			'cards' => array_values( array_map( static fn( array $card ): array => array( 'subject' => $subjectRow( $card['subject'] ), 'policy' => $card['policy'] ), $view['cards'] ) ),
			'students' => $view['students'], 'hidden_subjects' => $view['hidden_subjects'], 'excluded_students' => $view['excluded_students'],
			'edit' => array( 'nonce' => Nonce::Config->create(), 'actions' => array( 'save' => AjaxHook::SaveRankingSettings->jsAction() ) ),
		);
	}

	public function emailRows(): array {
		return array(
			'saved_templates' => $this->emailTemplates->readAll(),
			'email_types' => array(
				EmailTemplateType::OtpCode->value => array(
					'label' => 'OTP-код подтверждения (ученику)',
					'default_subject' => '[FS LMS] Одноразовый код подтверждения',
					'default_body' => (string) require FS_LMS_PATH . 'templates/emails/bodies/otp_code.php',
					'placeholders' => array( '{code}' => 'Одноразовый код (6 цифр)' ),
				),
				EmailTemplateType::WelcomeWithCredentials->value => array(
					'label' => 'Данные для входа после зачисления (родителю)',
					'default_subject' => '[FS LMS] Данные для входа',
					'default_body' => (string) require FS_LMS_PATH . 'templates/emails/bodies/welcome_with_credentials.php',
					'placeholders' => array(
						'{display_name}' => 'Имя пользователя', '{login}' => 'Логин (email)', '{password}' => 'Пароль',
						'{login_url}' => 'URL страницы входа', '{student_full_name}' => 'Фамилия Имя Отчество ученика',
						'{parent_first_name}' => 'Имя родителя', '{parent_middle_name}' => 'Отчество родителя',
					),
				),
			),
		);
	}

	public function consentRows(): array {
		$rows = array();
		foreach ( $this->consentDefinitions->readAll() as $key => $definition ) {
			$id = (int) ( $definition['page_id'] ?? 0 );
			$page = $id > 0 ? $this->posts->get( $id ) : null;
			$current = $page && $page->post_content ? $this->consentVersion( $key, $page->post_content, $page->post_modified, true ) : null;
			$versions = $current ? array( $current ) : array();
			foreach ( $page ? $this->posts->revisions( $id ) : array() as $revision ) {
				if ( '' !== $revision->post_content ) {
					$versions[] = $this->consentVersion( $key, $revision->post_content, $revision->post_date, false );
				}
			}
			$rows[] = array(
				'key' => $key, 'name' => (string) ( $definition['name'] ?? $key ),
				'published' => $page && 'publish' === $page->post_status,
				'editUrl' => $page ? $this->posts->editUrl( $id ) : '', 'current' => $current, 'versions' => $versions,
			);
		}
		return $rows;
	}

	public function importOptions( bool $canImport ): array {
		$subjects = $canImport ? $this->subjects->readAll() : array();
		$periods = $canImport ? $this->periods->readAll() : array();
		$modes = array();
		foreach ( ImportMode::cases() as $mode ) {
			$modes[ $mode->value ] = $mode->label();
		}
		return array(
			'headers' => ImportColumn::headers(),
			'examples' => ImportColumn::exampleRows(),
			'modes' => $modes,
			'subjects' => array_values( array_map( static fn( $subject ): array => array( 'key' => $subject->key, 'name' => $subject->name ), $subjects ) ),
			'periods' => array_values( array_map( static fn( array $period ): array => array( 'key' => $period['id'], 'name' => $period['name'] ), $periods ) ),
		);
	}

	private function consentVersion( string $key, string $content, string $date, bool $current ): array {
		$hash = hash( 'sha256', $content );
		$timestamp = strtotime( $date );
		return array(
			'hash' => $hash, 'current' => $current, 'date' => false === $timestamp ? '' : wp_date( 'd.m.Y H:i', $timestamp ),
			'href' => home_url( '/lms/consent/' . rawurlencode( $key ) . '/' . $hash . '/' ),
		);
	}

	/** @param DirectoryCard[] $cards */
	public function directories( array $cards, string $view ): array {
		$withSubjects = in_array( DirectoryCard::Subjects, $cards, true );
		$withRooms = in_array( DirectoryCard::Rooms, $cards, true );
		$withPeriods = in_array( DirectoryCard::Periods, $cards, true );
		$subjects = $withSubjects || $withRooms ? $this->subjects->readAll() : array();
		$groups = $withRooms || $withPeriods ? $this->groups->findAll() : array();
		$result = array();
		if ( $withSubjects ) {
			$data = $this->subjectRows( $view, $subjects );
			$subjectsByKey = array_column( $subjects, null, 'key' );
			$canChangeSubject = current_user_can( Capability::ManageSubjects->value );
			$rows = array();
			foreach ( $data['subject_counts'] as $key => $counts ) {
				$subject = $subjectsByKey[ $key ];
				$rows[] = $counts + array(
					'key' => $subject->key, 'name' => $subject->name, 'archived' => $subject->archived, 'color' => $subject->color,
					'avatar' => $this->avatars->attachmentUrl( $this->avatars->id( AvatarEntity::Subject, $subject->key ) ),
					'bank' => $subject->hasBank && $canChangeSubject ? (string) add_query_arg( array( 'page' => 'fs_subject_' . $subject->key ), admin_url( 'admin.php' ) ) : '',
				);
			}
			$active = count( array_filter( $subjects, static fn( $subject ): bool => ! $subject->archived ) );
			$result['subjects'] = array(
				'rows' => $rows, 'view' => $data['subject_view'], 'active' => $active, 'archived' => count( $subjects ) - $active,
				'edit' => $canChangeSubject ? array(
					'nonce' => Nonce::Subject->create(), 'actions' => array(
						'create' => AjaxHook::StoreSubject->jsAction(), 'save' => AjaxHook::UpdateSubject->jsAction(),
						'archive' => AjaxHook::ToggleSubjectArchive->jsAction(),
						'getCheck' => AjaxHook::CheckSubjectDeletion->jsAction(), 'delete' => AjaxHook::DeleteSubject->jsAction(),
						'exportJson' => AjaxHook::ExportSubject->jsAction(), 'getPreviewJson' => AjaxHook::PreviewSubjectImport->jsAction(),
						'importJson' => AjaxHook::ImportSubject->jsAction(),
					),
				) : null,
				'bundle' => $canChangeSubject ? array(
					'nonce' => Nonce::SubjectBundle->create(),
					'actions' => array(
						'exportZip' => AjaxHook::ExportSubjectBundle->jsAction(), 'getPreviewZip' => AjaxHook::PreviewSubjectBundle->jsAction(),
						'importZip' => AjaxHook::ImportSubjectBundle->jsAction(),
					),
					'allowStudents' => current_user_can( Capability::ExportPII->value ),
				) : null,
			);
		}
		if ( $withPeriods ) {
			$data = $this->periodRows( $groups );
			$rows = array();
			foreach ( $data['academic_periods'] as $period ) {
				$row = AcademicPeriodDTO::fromArray( $period )->toArray();
				$rows[] = $row + array( 'groups' => $data['period_group_counts'][ $row['id'] ] ?? 0 );
			}
			$canEdit = current_user_can( Capability::Admin->value );
			$result['periods'] = array(
				'rows' => $rows,
				'edit' => $canEdit ? array( 'nonce' => Nonce::Manager->create(), 'actions' => array( 'save' => AjaxHook::SaveAcademicPeriod->jsAction() ) ) : null,
				'delete' => $canEdit ? array( 'nonce' => Nonce::DeletePeriod->create(), 'actions' => array(
					'getCheck' => AjaxHook::CheckPeriodDeletion->jsAction(), 'delete' => AjaxHook::DeletePeriod->jsAction(),
				) ) : null,
			);
		}
		if ( $withRooms ) {
			$data = $this->roomRows( $groups );
			$rows = array_map( static fn( $room ): array => $room->toArray() + array( 'groups' => $data['rooms_groups'][ $room->id ] ?? array() ), $data['rooms'] );
			$result['rooms'] = array(
				'rows' => $rows,
				'subjects' => array_values( array_map( static fn( $subject ): array => array( 'key' => $subject->key, 'name' => $subject->name, 'archived' => $subject->archived ), $subjects ) ),
				'edit' => array( 'nonce' => Nonce::Room->create(), 'actions' => array( 'save' => AjaxHook::SaveRoom->jsAction(), 'delete' => AjaxHook::DeleteRoom->jsAction() ) ),
			);
		}
		return $result;
	}

	private function subjectRows( string $view, ?array $subjects = null ): array {
		$subjects ??= $this->subjects->readAll();
		$archived = 'archived' === $view;
		$visible = array_filter( $subjects, static fn( $subject ): bool => $subject->archived === $archived );
		$groupCounts = $this->groups->countForSubjectKeys( array_column( $visible, 'key' ) );
		$statuses = array( 'publish', 'draft', 'pending', 'private', 'future', 'fs_archived' );
		$counts = array();
		foreach ( $visible as $subject ) {
			$key = $subject->key;
			$counts[ $key ] = array(
				'groups'   => $groupCounts[ $key ] ?? 0,
				'tasks'    => $subject->hasBank ? $this->posts->countByStatuses( PostTypeResolver::tasks( $key ), $statuses ) : null,
				'articles' => $subject->hasBank ? $this->posts->countByStatuses( PostTypeResolver::articles( $key ), $statuses ) : null,
			);
		}
		return array( 'subjects' => $subjects, 'subject_view' => $archived ? 'archived' : 'active', 'subject_counts' => $counts );
	}

	private function periodRows( ?array $groups = null ): array {
		$periods = $this->periods->readAll();
		$counts = array();
		foreach ( $periods as $period ) {
			$id = (string) ( $period['id'] ?? '' );
			if ( '' !== $id ) {
				$counts[ $id ] = 0;
			}
		}
		foreach ( $groups ?? $this->groups->findAll() as $group ) {
			$id = (string) ( $group->academic_period_id ?? '' );
			if ( isset( $counts[ $id ] ) && (int) ( $group->self_paced_course_id ?? 0 ) <= 0 ) {
				++$counts[ $id ];
			}
		}
		return array( 'academic_periods' => $periods, 'period_group_counts' => $counts );
	}

	public function roomRows( ?array $groups = null ): array {
		$rooms = $this->rooms->findAll();
		$roomGroups = array();
		foreach ( $groups ?? $this->groups->findAll() as $group ) {
			if ( (int) ( $group->self_paced_course_id ?? 0 ) > 0 ) {
				continue;
			}
			$byRoom = array();
			$meetings = json_decode( $group->meetings ?? '[]', true );
			foreach ( is_array( $meetings ) ? $meetings : array() as $meeting ) {
				if ( ! is_array( $meeting ) || ! is_string( $meeting['day'] ?? null ) || null === WeekDay::tryFrom( $meeting['day'] ) ) {
					continue;
				}
				$roomId = filter_var( $meeting['room'] ?? null, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
				if ( false !== $roomId ) {
					$byRoom[ $roomId ][] = array(
						'day' => $meeting['day'], 'start' => is_string( $meeting['start'] ?? null ) ? $meeting['start'] : '',
						'end' => is_string( $meeting['end'] ?? null ) ? $meeting['end'] : '',
					);
				}
			}
			foreach ( $byRoom as $roomId => $meetings ) {
				$roomGroups[ $roomId ][] = array( 'name' => $group->name, 'schedule' => WeekDay::formatSchedule( $meetings ) );
			}
		}
		return array( 'rooms' => $rooms, 'rooms_groups' => $roomGroups );
	}

	public function avatarRows(): array {
		$subjectNames = array();
		$subjects = array();
		foreach ( $this->subjects->readAll() as $subject ) {
			$key = $subject->key;
			$subjectNames[ $key ] = $subject->name;
			$avatarId = $this->avatars->id( AvatarEntity::Subject, $key );
			$subjects[] = array(
				'key' => $key, 'name' => $subject->name, 'archived' => $subject->archived, 'color' => $subject->color,
				'id' => $avatarId, 'url' => $this->avatars->attachmentUrl( $avatarId ),
			);
		}
		$groups = array();
		foreach ( $this->groups->findAll() as $group ) {
			if ( (int) ( $group->self_paced_course_id ?? 0 ) > 0 || ! empty( $group->deleted_at ) ) {
				continue;
			}
			$id = (string) $group->id;
			$avatarId = $this->avatars->id( AvatarEntity::Group, $id );
			$groups[] = array(
				'key' => $id, 'name' => (string) $group->name, 'subject' => $subjectNames[ $group->subject_key ] ?? (string) $group->subject_key,
				'subjectKey' => (string) $group->subject_key,
				'id' => $avatarId,
				'url' => $this->avatars->attachmentUrl( $avatarId ),
			);
		}
		$brandId = $this->avatars->id( AvatarEntity::Brand, '' );
		return array( 'brand' => array( 'id' => $brandId, 'url' => $this->avatars->attachmentUrl( $brandId ) ), 'groups' => $groups, 'subjects' => $subjects, 'families' => array_column( SubjectColor::cases(), 'name', 'value' ) );
	}
}
