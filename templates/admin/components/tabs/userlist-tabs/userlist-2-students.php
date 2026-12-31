<?php

declare( strict_types=1 );
/**
 * Таб "Ученики" — таблица зачисленных учеников.
 * Рендерится из templates/admin/userlist.php.
 *
 * @package FS LMS
 */

use Inc\Enums\Access\Capability;
use Inc\Enums\Enrollment\EnrollmentStatus;
use Inc\Enums\Course\WeekDay;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\PersonRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Services\Log\LogNameResolver;

require_once FS_LMS_PATH . 'templates/admin/components/UI/ui_renderers.php';
require_once FS_LMS_PATH . 'templates/admin/components/UI/row_actions.php';

defined( 'ABSPATH' ) || exit;

if ( ! current_user_can( Capability::ManageApplications->value ) ) {
	echo '<p>' . esc_html__( 'Доступ запрещён.', 'fs-lms' ) . '</p>';
	return;
}

$recordRepo  = new StudentRecordRepository();
$canExport = current_user_can( Capability::ManageLmsPlatform->value ) && current_user_can( Capability::ExportPII->value );

$personRepo  = new PersonRepository();
$groupRepo   = new GroupsRepository();
$subjectRepo = new SubjectRepository();

$subjectFilter = sanitize_key( wp_unslash( $_GET['subject_key'] ?? '' ) );
$groupFilter   = (int) ( $_GET['group_id'] ?? 0 );
$nameFilter    = trim( sanitize_text_field( wp_unslash( $_GET['student_name'] ?? '' ) ) );
$orderby       = 'student_name' === sanitize_key( wp_unslash( $_GET['orderby'] ?? '' ) ) ? 'student_name' : 'enrolled_at';
$order         = 'asc' === sanitize_key( wp_unslash( $_GET['order'] ?? '' ) ) ? 'ASC' : 'DESC';

$filters = array( 'status' => EnrollmentStatus::Active->value );
if ( '' !== $subjectFilter ) {
	$filters['subject_key'] = $subjectFilter;
}
if ( $groupFilter > 0 ) {
	$filters['group_id'] = $groupFilter;
}
if ( '' !== $nameFilter ) {
	$filters['student_name'] = $nameFilter;
}

// Без пагинации: массовые действия («Экспортировать», «Отчислить») работают по
// отмеченным строкам, и выбрать всех учеников можно только когда они все на странице.
$studentIds = $recordRepo->listDistinctStudentIds( $filters, 1, 0, $orderby, $order );
$total      = $recordRepo->countDistinctStudents( $filters );

$allSubjects = array();
foreach ( $subjectRepo->readAll() as $dto ) {
	$allSubjects[ $dto->key ] = $dto->name;
}

$canTransfer = current_user_can( Capability::ManagePersons->value ) && current_user_can( Capability::EnrollStudent->value );
$transferGroups = array();
$groupOptions = array();
foreach ( $groupRepo->findAll() as $g ) {
	if ( $canTransfer && ! $g->deleted_at && ! $g->self_paced_course_id ) {
		$transferGroups[ $g->id ] = $g;
	}
	$groupOptions[ $g->id ] = $g->name . ' (' . ( $allSubjects[ $g->subject_key ] ?? $g->subject_key ) . ')';
}

$pageSlug      = sanitize_key( $_GET['page'] ?? '' );
$baseUrl       = add_query_arg( array( 'page' => $pageSlug, 'tab' => 'tab-2' ), admin_url( 'admin.php' ) );
$activeFilters = array_filter( array(
	'subject_key'  => $subjectFilter,
	'group_id'     => $groupFilter ?: '',
	'student_name' => $nameFilter,
) );
$sortUrl    = add_query_arg( $activeFilters, $baseUrl );

?>

<div class="fs-lms-students fs-logs-tab">

	<div class="tablenav top fs-students-bulk-bar">
		<div class="alignleft actions bulkactions">
			<label for="js-bulk-action" class="screen-reader-text">Выберите действие</label>
			<select id="js-bulk-action">
				<option value="">— Массовые действия —</option>
				<?php if ( $canTransfer ) : ?>
					<option value="expel">Отчислить</option>
				<?php endif; ?>
				<?php if ( $canExport ) : ?>
					<option value="export">Экспортировать</option>
				<?php endif; ?>
			</select>
			<button type="button" id="js-bulk-apply" class="button action">Применить</button>
		</div>
	</div>

	<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="fs-logs-filters fs-logs-filters--wide">
		<input type="hidden" name="page" value="<?php echo esc_attr( $pageSlug ); ?>">
		<input type="hidden" name="tab"  value="tab-2">

		<?php // Поиск по ФИО целиком: в таблице показано «Фамилия Имя Отчество», его же и вводят. ?>
		<label for="fs-students-search" class="screen-reader-text">Поиск по ФИО ученика</label>
		<input type="search" id="fs-students-search" name="student_name"
			value="<?php echo esc_attr( $nameFilter ); ?>"
			placeholder="ФИО ученика">

		<?php render_fs_select( array(
			'name'      => 'subject_key',
			'options'   => $allSubjects,
			'selected'  => $subjectFilter,
			'all_label' => 'Все предметы',
		) ); ?>

		<?php render_fs_select( array(
			'name'      => 'group_id',
			'options'   => $groupOptions,
			'selected'  => $groupFilter ?: '',
			'all_label' => 'Все группы',
		) ); ?>

		<button type="submit" class="button">Применить</button>

		<?php if ( ! empty( $activeFilters ) ) : ?>
			<a href="<?php echo esc_url( $baseUrl ); ?>" class="button">Сбросить</a>
		<?php endif; ?>
	</form>

	<p class="fs-logs-summary">
		Найдено учеников: <strong><?php echo number_format_i18n( $total ); ?></strong>
		<?php if ( ! empty( $activeFilters ) ) : ?><em>(с фильтрами)</em><?php endif; ?>
	</p>

	<table class="wp-list-table widefat fixed striped fs-table fs-table--applications">

		<thead>
		<tr>
			<th class="column-cb check-column"><input type="checkbox" id="js-select-all-students"></th>
			<th class="column-title column-primary tw-15">
				<?php echo LogNameResolver::sortableHeader( 'ФИО ученика', 'student_name', $orderby, strtolower( $order ), $sortUrl ); // phpcs:ignore ?>
			</th>
			<th class="column-title tw-20">
				<?php esc_html_e( 'Предмет', 'fs-lms' ); ?>
			</th>
			<th class="column-title tw-10">
				<?php esc_html_e( 'Группа', 'fs-lms' ); ?>
			</th>
			<th class="column-title">
				<?php esc_html_e( 'Расписание', 'fs-lms' ); ?>
			</th>
			<th class="column-title tw-7">
				<?php esc_html_e( 'Номер договора', 'fs-lms' ); ?>
			</th>
			<th class="column-title tw-7">
				<?php esc_html_e( 'Действия', 'fs-lms' ); ?>
			</th>
		</tr>
		</thead>

		<tbody id="the-list">
		<?php if ( empty( $studentIds ) ) : ?>
			<tr>
				<td colspan="7">
					<div class="notice notice-info inline fs-table__no-items">
						<p><?php esc_html_e( 'Зачисленных учеников пока нет.', 'fs-lms' ); ?></p>
					</div>
				</td>
			</tr>

		<?php else : ?>
			<?php foreach ( $studentIds as $studentPersonId ) :
				$studentRecords = $recordRepo->findActiveByStudent( $studentPersonId );
				if ( empty( $studentRecords ) ) { continue; }

				$firstRecord = $studentRecords[0];
				$person      = $personRepo->find( $studentPersonId );

				// Имя ученика — ФИО персоны (с отчеством, как у родителей);
				// display_name учётки отчества не содержит и нужен только фолбэком.
				$studentName = '—';
				$wpUser      = null;
				if ( $person !== null ) {
					$wpUser      = $person->wpUserId ? get_userdata( $person->wpUserId ) : null;
					$studentName = $person->fullName() ?: ( $wpUser ? $wpUser->display_name : '' ) ?: '—';
				}

				// Имя родителя из первой записи
				$parentName = '';
				if ( $firstRecord->parentPersonId ) {
					$parentPerson = $personRepo->find( $firstRecord->parentPersonId );
					if ( $parentPerson !== null ) {
						$parentWpUser = $parentPerson->wpUserId ? get_userdata( $parentPerson->wpUserId ) : null;
						$parentName   = $parentPerson->fullName() ?: ( $parentWpUser ? $parentWpUser->display_name : '' );
					}
				}

				// Данные по каждой записи (один проход — без дублирования findById)
				$subjectParts    = array();
				$groupParts      = array();
				$scheduleParts   = array();
				$contractParts   = array();
				$enrollmentsList = array();
				$transferRecords = array();

				$firstSubjectName = '—';
				$firstGroupTitle  = '—';
				$firstScheduleStr = '';

				foreach ( $studentRecords as $idx => $record ) {
					$groupId = (int) ( $record->groupId ?? 0 );
					$group   = $groupId ? $groupRepo->findById( $groupId ) : null;

					$subjectName   = $group !== null
						? ( $allSubjects[ $group->subject_key ] ?? $group->subject_key )
						: '—';
					$groupTitle    = $group?->name ?? '—';
					$scheduleArray = $group !== null && is_string( $group->meetings )
						? ( json_decode( $group->meetings, true ) ?? array() )
						: array();
					$scheduleStr   = WeekDay::formatSchedule( $scheduleArray );

					$subjectParts[]  = $subjectName;
					$groupParts[]    = $groupTitle;
					$scheduleParts[] = $scheduleStr !== '' ? $scheduleStr : '—';
					$contractParts[] = $record->contractNo ?? '—';

					if ( ! $record->isTrial && isset( $transferGroups[ $groupId ] ) ) {
						$transferRecords[] = array( 'id' => $record->id, 'group' => $groupId, 'subject' => $group->subject_key, 'name' => $groupTitle, 'shared' => ! empty( $group->is_shared ) );
					}

					$enrollmentsList[] = array(
						'record_id'    => $record->id,
						'group_id'     => $groupId,
						'subject_name' => $subjectName,
						'group_title'  => $groupTitle,
					);

					if ( 0 === $idx ) {
						$firstSubjectName = $subjectName;
						$firstGroupTitle  = $groupTitle;
						$firstScheduleStr = $scheduleStr;
					}
				}

				// HTML-строки для ячеек
				$subjectHtml  = implode( '<br>', array_map( 'esc_html', $subjectParts ) );
				$groupHtml    = implode( '<br>', array_map( 'esc_html', $groupParts ) );
				$scheduleHtml = implode( '<br>', array_map( 'esc_html', $scheduleParts ) );
				$contractHtml = implode( '<br>', array_map( 'esc_html', $contractParts ) );

				// data-enrollment: данные первой записи для мгновенного предзаполнения модалки
				$enrollmentData = array(
					'subject'                  => $firstSubjectName,
					'group'                    => $firstGroupTitle,
					'schedule'                 => $firstScheduleStr,
					'contract_no'              => $firstRecord->contractNo   ?? '',
					'contract_date'            => $firstRecord->contractDate ?? '',
					'order_no'                 => $firstRecord->orderNo      ?? '',
					'order_date'               => $firstRecord->orderDate    ?? '',
					'enrolled_at'              => substr( $firstRecord->enrolledAt, 0, 10 ),
					'student_last_name'        => $person?->lastName   ?? '',
					'student_first_name'       => $person?->firstName  ?? '',
					'student_middle_name'      => $person?->middleName ?? '',
					'student_full_name'        => $studentName,
					'student_birth_date'       => $person?->birthDate  ?? '',
					'student_email'            => '',
					'student_phone'            => '',
					'student_school'           => $person?->school ?? '',
					'student_grade'            => $person?->grade  ?? '',
					'student_doc_type'         => '',
					'student_doc_number'       => '',
					'student_inn'              => '',
					'guardian_full_name'       => $parentName,
					'guardian_birth_date'      => '',
					'guardian_email'           => '',
					'guardian_phone'           => '',
					'guardian_doc_type'        => '',
					'guardian_doc_number'      => '',
					'guardian_doc_issued_by'   => '',
					'guardian_doc_issued_date' => '',
					'guardian_inn'             => '',
					'guardian_address'         => '',
				);

				$wpUserId             = $person?->wpUserId ?? 0;
				$enrollmentsJson      = (string) wp_json_encode( $enrollmentsList );
			?>
			<tr data-enrollment="<?php echo esc_attr( (string) wp_json_encode( $enrollmentData ) ); ?>" data-wp-user-id="<?php echo esc_attr( (string) $wpUserId ); ?>">

				<td class="check-column"><input type="checkbox" class="js-student-cb" value="<?php echo esc_attr( (string) $wpUserId ); ?>" data-student-name="<?php echo esc_attr( $studentName ); ?>"></td>

				<td class="column-title">
					<?php echo esc_html( $studentName ); ?>
				</td>

				<td class="column-title">
					<?php echo wp_kses( $subjectHtml, array( 'br' => array() ) ); ?>
				</td>

				<td class="column-title">
					<?php echo wp_kses( $groupHtml, array( 'br' => array() ) ); ?>
				</td>

				<td>
					<?php echo wp_kses( $scheduleHtml, array( 'br' => array() ) ); ?>
				</td>

				<td>
					<?php echo wp_kses( $contractHtml, array( 'br' => array() ) ); ?>
				</td>

				<td class="column-actions">
					<?php
					render_fs_row_actions( array(
						array(
							'label' => __( 'Просмотр', 'fs-lms' ),
							'class' => 'js-view-person',
							'icon' => \Inc\Enums\Ui\Icon::ActionView,
							'data-person-id' => (string) $studentPersonId,
							'data-wp-user-id' => (string) $wpUserId,
							'data-person-type' => 'student',
							'data-display-name' => $studentName,
							'data-email' => $wpUser?->user_email ?? '',
							'data-user-login' => $wpUser ? $wpUser->user_login : '',
						),
						$canExport ? array(
							'label' => __( 'Экспорт', 'fs-lms' ),
							'class' => 'js-export-person',
							'data-person-id' => (int) $studentPersonId,
							'data-person-type' => 'student',
						) : null,
						$transferRecords ? array(
							'label' => __( 'Перевести', 'fs-lms' ),
							'class' => 'js-transfer-student',
							'data-person' => (int) $studentPersonId,
							'data-name' => $studentName,
							'data-records' => (string) wp_json_encode( $transferRecords ),
						) : null,
						$canTransfer ? array(
							'label' => __( 'Отчислить', 'fs-lms' ),
							'class' => 'js-expel-student fs-text-danger',
							'icon' => \Inc\Enums\Ui\Icon::ActionExpel,
							'data-expel-student-id' => (int) $wpUserId,
							'data-expel-student-name' => $studentName,
							'data-expel-enrollments' => $enrollmentsJson,
						) : null,
					), ! empty( $manage_panel ) );
					?>
				</td>

			</tr>
			<?php endforeach; ?>
		<?php endif; ?>
		</tbody>
	</table>

</div>

<?php if ( $canTransfer ) : ?>
<div id="fs-transfer-student" class="fs-lms-modal hidden" role="dialog" aria-modal="true" aria-labelledby="fs-transfer-title">
	<div class="fs-lms-modal-backdrop"></div>
	<form class="fs-lms-modal-content fs-modal-sm">
		<div class="fs-lms-modal-header">
			<h2 id="fs-transfer-title" class="fs-lms-modal-title">Перевести ученика</h2>
			<button type="button" class="fs-lms-modal-close fs-close" aria-label="Закрыть">&times;</button>
		</div>
		<div class="fs-lms-modal-body">
			<p class="js-student-name"></p>
			<div class="fs-form-group">
				<label for="fs-transfer-from">Из группы</label>
				<select id="fs-transfer-from" name="record_id" required></select>
			</div>
			<div class="fs-form-group">
				<label for="fs-transfer-to">В группу</label>
				<select id="fs-transfer-to" name="group_id" required>
					<option value="">Выберите группу</option>
					<?php foreach ( $transferGroups as $group ) : ?>
						<option value="<?php echo esc_attr( (string) $group->id ); ?>" data-subject="<?php echo esc_attr( $group->subject_key ); ?>" data-shared="<?php echo ! empty( $group->is_shared ) ? '1' : '0'; ?>">
							<?php echo esc_html( $group->name . ' · ' . $group->academic_period_id ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>
			<p>В новую группу перейдут ответы и оценки по общим работам и экзаменам.</p>
			<p role="alert" aria-live="polite"></p>
		</div>
		<div class="fs-lms-modal-footer">
			<button type="button" class="button fs-lms-modal-cancel">Отмена</button>
			<button type="submit" class="button button-primary">Перевести</button>
		</div>
	</form>
</div>
<?php endif; ?>

<?php require_once FS_LMS_PATH . 'templates/admin/components/modals/enrollment/person/student-person-modal.php'; ?>

<?php require_once FS_LMS_PATH . 'templates/admin/components/modals/pii-export-modal.php'; ?>
