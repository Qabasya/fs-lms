<?php

declare( strict_types=1 );

namespace Inc\MetaBoxes\Templates;

use Inc\Enums\Subject\TemplateCategory;
use Inc\MetaBoxes\Fields\ConditionField;
use Inc\MetaBoxes\Fields\CheckboxField;

/**
 * Class BaseTemplate
 *
 * Абстрактный базовый класс для всех шаблонов метабоксов.
 *
 * Отвечает за хранение списка полей шаблона и их массовый рендеринг.
 * Не знает, какие конкретно поля в нём лежат, просто умеет по ним "пробегаться"
 * и делегировать рендеринг каждому полю.
 *
 * Паттерн: Template Method — определяет общий алгоритм рендеринга,
 *          а конкретные реализации задают get_id(), get_name() и состав полей.
 *
 * @package Inc\MetaBoxes\Templates
 */
abstract class BaseTemplate {
	/**
	 * Список полей в шаблоне.
	 *
	 * Структура:
	 * [
	 *     'field_id' => [
	 *         'label'  => 'Название поля',
	 *         'object' => FieldInstance  // Экземпляр класса поля (InputField, TextareaField и т.д.)
	 *     ]
	 * ]
	 *
	 * @var array<string, array{label: string, object: object}>
	 */
	public array $fields = array();

	/**
	 * Необязательное общее (типовое) условие — первое поле шаблонов Standard/Code/File/FileCode/FileAnswer.
	 * Ключ `common_condition` стоит раньше `task_condition`, поэтому при сборке условия
	 * (`ksort` в TaskMetaService) общая часть идёт первой; в тренажёре и курсе она свёрнута.
	 *
	 * @return array{label: string, object: ConditionField, optional: bool}
	 */
	protected function commonConditionField(): array {
		return array(
			'label'    => 'Общее условие (необязательно):',
			'object'   => new ConditionField(),
			'optional' => true,
			// Рисуется отдельным метабоксом «Общее условие» ({@see self::separateFieldIds()}):
			// его можно свернуть/скрыть через «Настройки экрана» и оно не лезет в начало основной формы.
			'separate' => true,
		);
	}

	/** @return array{label: string, object: CheckboxField, optional: bool, default: int} */
	protected function renameFilesField(): array {
		return array(
			'label'    => 'Переименовывать файлы по номеру задания',
			'object'   => new CheckboxField(),
			'optional' => true,
			'default'  => 1,
		);
	}

	/**
	 * Поля шаблона, которые выносятся в отдельный метабокс (флаг `separate`).
	 * Основная форма ({@see self::render()}) их пропускает; сохраняются они как обычно —
	 * через {@see self::get_fields()}.
	 *
	 * @return string[]
	 */
	public function separateFieldIds(): array {
		return array_keys( array_filter( $this->get_fields(), static fn( array $config ): bool => ! empty( $config['separate'] ) ) );
	}

	/**
	 * Поля с эталонным ответом (флаг `answer`) — строка ответа, с которой сверяет чекер.
	 *
	 * @return string[]
	 */
	public function answerFieldIds(): array {
		return array_keys( array_filter( $this->get_fields(), static fn( array $config ): bool => ! empty( $config['answer'] ) ) );
	}

	/**
	 * Мета задания без эталонного ответа — для копии задания ({@see \Inc\Managers\Subject\TaskManager::duplicate()}).
	 * Шаблоны, где ответ — не отдельное поле, а часть структуры, переопределяют метод
	 * ({@see ChoiceTaskTemplate}). У сопоставления, порядка и пропусков ответ и есть
	 * условие — там снимать нечего.
	 *
	 * @param array<string, mixed> $meta Мета задания (PostMetaName::Meta)
	 *
	 * @return array<string, mixed>
	 */
	public function stripAnswer( array $meta ): array {
		foreach ( $this->answerFieldIds() as $field_id ) {
			if ( array_key_exists( $field_id, $meta ) ) {
				$meta[ $field_id ] = '';
			}
		}

		return $meta;
	}

	/**
	 * Возвращает уникальное имя (ID) шаблона.
	 *
	 * Используется для идентификации шаблона в системе.
	 *
	 * @return string Уникальный идентификатор шаблона (например, 'standard_task')
	 */
	abstract public function get_id(): string;

	/**
	 * Возвращает человекочитаемое название шаблона.
	 *
	 * Отображается в интерфейсе при выборе типа задания.
	 *
	 * @return string Название шаблона (например, 'Стандартное задание')
	 */
	abstract public function get_name(): string;

	/**
	 * Категория шаблона — крупное деление по типу взаимодействия (question|code).
	 * По умолчанию «Вопрос» (вписать ответ); code-шаблоны переопределяют.
	 * Type-first меню добавления шага фильтрует шаблоны/кандидатов по категории.
	 */
	public function get_category(): TemplateCategory {
		return TemplateCategory::Question;
	}

	/**
	 * Разворачивает составной шаблон в список отдельно оцениваемых элементов для экзамена (T7.12).
	 * Дефолт — пустой массив: шаблон не разворачивается (один элемент = сам шаблон).
	 * ThreeInOneTemplate переопределяет и возвращает три суб-задания (19 / 20 / 21).
	 *
	 * @return array{key: string, condition_field: string, answer_field: string}[]
	 */
	public function expandsForExam(): array {
		return [];
	}

	/**
	 * Отрисовывает все поля шаблона, включая подсказку.
	 *
	 * Значения меты приходят снаружи (PostManager::taskMeta) — шаблон только
	 * рисует и сам в данные не ходит.
	 *
	 * @param \WP_Post             $post   Объект текущего поста
	 * @param array<string, mixed> $values Мета задания (PostMetaName::Meta)
	 *
	 * @return void
	 */
	public function render( \WP_Post $post, array $values ): void {
		echo '<div class="fs-lms-template-wrapper" id="template-' . esc_attr( $this->get_id() ) . '">';

		foreach ( $this->get_fields() as $field_id => $config ) {
			if ( ! empty( $config['separate'] ) ) {
				continue;
			}

			$field = $config['object'];
			$value = $values[ $field_id ] ?? $config['default'] ?? '';
			$field->render( $post, $field_id, $config['label'], $value );
		}

		echo '</div>';
	}

	/**
	 * Отрисовывает подмножество полей шаблона — без общей обёртки `render()`
	 * (id/класс контейнера рисует шаблон-вызывающий). Нужен, когда состав шаблона
	 * распределяется по НЕСКОЛЬКИМ метабоксам (напр. «Тип экзамена» /
	 * «Настройки контрольной» / «Таблица перевода баллов» — три метабокса поверх
	 * одного `AssessmentTemplate::get_fields()`, см. .docs/Tasks.md). Источник
	 * полей не дублируется — состав и порядок по-прежнему задаёт get_fields().
	 *
	 * @param \WP_Post             $post
	 * @param array<string, mixed> $values   Мета задания (PostMetaName::Meta)
	 * @param string[]             $fieldIds Какие field_id рендерить (остальные пропускаются)
	 *
	 * @return void
	 */
	public function renderFields( \WP_Post $post, array $values, array $fieldIds ): void {
		foreach ( $this->get_fields() as $field_id => $config ) {
			if ( ! in_array( $field_id, $fieldIds, true ) ) {
				continue;
			}
			$field = $config['object'];
			$value = $values[ $field_id ] ?? $config['default'] ?? '';
			$field->render( $post, $field_id, $config['label'], $value );
		}
	}

	/**
	 * Возвращает поля шаблона без подсказки (для рендеринга основного метабокса и схемы редактора).
	 * Подсказка вынесена в отдельный метабокс — сохраняется через MetaBoxController.
	 *
	 * @return array<string, array{label: string, object: object}> Список полей
	 */
	public function get_fields(): array {
		return $this->fields;
	}

	/**
	 * Возвращает схему полей шаблона для JS-редактора задач.
	 *
	 * @return array{id: string, label: string, category: string, fields: list<array{key: string, label: string, type: string, config: array}>}
	 */
	public function getEditorSchema(): array {
		$fields = [];
		foreach ( $this->get_fields() as $key => $config ) {
			$fields[] = [
				'key'    => $key,
				'label'  => $config['label'],
				'type'   => $config['object']->editorType(),
				'config' => $config['object']->editorConfig(),
			];
		}

		return [
			'id'       => $this->get_id(),
			'label'    => $this->get_name(),
			'category' => $this->get_category()->value,
			'fields'   => $fields,
		];
	}


}
