<?php
require_once FS_LMS_PATH . 'templates/admin/components/UI/ui_renderers.php';
?>
<div id="fs-academic-period-modal" class="fs-lms-modal hidden fs-admin-ui">
    <div class="fs-lms-modal-backdrop"></div>

    <div class="fs-lms-modal-content fs-modal-md">
        <div class="fs-lms-modal-header">
            <h2 class="fs-lms-modal-title" id="period-modal-title">Создать учебный период</h2>
            <button type="button" class="fs-lms-modal-close fs-close js-modal-close" aria-label="Закрыть">&times;</button>
        </div>

        <div class="fs-lms-modal-body">
            <form id="fs-academic-period-form" autocomplete="off">



                <?php render_fs_input_field( [
                    'id' => 'period_name', 'variant' => 'modal',
                    'label' => 'Название периода (например: Осенний триместр 2026)',
                    'placeholder' => 'Введите название периода...', 'required' => true,
                ] ); ?>

                <!-- Технический ключ генерируется автоматически из названия; пользователю не показывается.
                     Скрытое поле хранит ключ только при редактировании существующего периода. -->
                <input type="hidden" id="period_id" value="">

                <div class="fs-form-row">
                    <?php render_fs_input_field( [
                        'id' => 'period_start_date', 'variant' => 'modal',
                        'label' => 'Дата начала', 'type' => 'date', 'required' => true,
                    ] ); ?>

                    <?php render_fs_input_field( [
                        'id' => 'period_end_date', 'variant' => 'modal',
                        'label' => 'Дата окончания', 'type' => 'date', 'required' => true,
                    ] ); ?>
                </div>

                <div class="fs-form-group">
                    <label>Выходные</label>
                    <p class="description">Даты включительно; действуют для всех групп периода при автораспределении.</p>
                    <div class="js-period-holidays"></div>
                    <button type="button" class="button js-period-add-holiday">Добавить выходные</button>
                </div>

                <div class="fs-form-group">
                    <label class="fs-checkbox-label">
                        <input type="checkbox" id="period_is_current" value="1">
                        <span>Сделать этот период Текущим</span>
                    </label>
                </div>

                <input type="hidden" id="period_action_type" value="add">

                <div class="fs-lms-modal-footer">
                    <button type="button" class="button fs-lms-modal-cancel">Отмена</button>
                    <button type="submit" class="button button-primary" id="period-submit-btn">Создать период</button>
                </div>
            </form>
        </div>
    </div>
</div>
