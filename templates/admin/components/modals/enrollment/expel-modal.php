<?php
/**
 * Модал подтверждения отчисления студента.
 * Рендерится через ExpulsionController::renderModal() в admin_footer.
 *
 * @var string $nonce Nonce для действия отчисления
 */

use Inc\Enums\Enrollment\ExpulsionReasons;

require_once FS_LMS_PATH . 'templates/admin/components/UI/ui_renderers.php';
?>

<div id="fs-expel-modal" class="fs-lms-modal hidden fs-admin-ui" aria-modal="true" role="dialog">
	<div class="fs-lms-modal-backdrop"></div>

	<div class="fs-lms-modal-content fs-modal-sm">
		<div class="fs-lms-modal-header">
			<h2 class="fs-lms-modal-title">Отчислить ученика</h2>
			<button type="button" class="fs-lms-modal-close fs-close js-modal-close" aria-label="Закрыть">&times;</button>
		</div>

		<div class="fs-lms-modal-body">
			<p class="fs-expel-warning">
				<span class="dashicons dashicons-warning"></span>
				Будут удалены профили ученика и родителя. Данные сохранятся в архиве.
			</p>

			<p class="fs-expel-student-name"></p>

			<form id="fs-expel-form" autocomplete="off">
				<input type="hidden" name="student_id" value="">

				<div class="fs-form-group" id="fs-expel-group-wrap" hidden>
					<label for="expel-record">Группа</label>
					<select id="expel-record" name="record_id">
						<option value="">Выберите группу</option>
					</select>
				</div>

                <?php
                $options = [];
                foreach ( ExpulsionReasons::cases() as $reason ) {
                    if ( ExpulsionReasons::Transfer !== $reason ) {
                        $options[ $reason->value ] = $reason->value;
                    }
                }
                render_fs_select( [
                    'id' => 'expel-reason', 'name' => 'reason', 'variant' => 'modal',
                    'label' => 'Причина отчисления', 'all_label' => 'Выберите причину', 'options' => $options,
                    'attributes' => [ 'data-other-value' => ExpulsionReasons::Other->value ],
                ] );
                ?>

                <div class="fs-form-group" id="fs-expel-custom-reason-wrap" hidden>
                    <label for="expel-custom-reason">Уточните причину</label>
                    <textarea
                            id="expel-custom-reason"
                            name="custom_reason"
                            rows="3"
                            placeholder="Уточните причину отчисления..."
                    ></textarea>
                </div>
			</form>
		</div>

		<div class="fs-lms-modal-footer">
			<button type="button" class="button fs-lms-modal-cancel js-modal-close">Отмена</button>
			<button type="submit" form="fs-expel-form" class="button button-link-delete js-expel-confirm">
				Отчислить
			</button>
		</div>
	</div>
</div>
