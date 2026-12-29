<?php
/** @var string $teacher_name */
/** @var string $event_title */
/** @var int $grade */
/** @var string $signup_url */
return array(
	'subject' => '[FS LMS] Приглашение на экзамен',
	'body' => '<p>Здравствуйте, ' . esc_html( $teacher_name ) . '!</p><p>Приглашаем учащихся ' . esc_html( (string) $grade ) . '-го класса на экзамен «' . esc_html( $event_title ) . '».</p><p>Передайте ученикам <a href="' . esc_url( $signup_url ) . '">ссылку для записи</a>.</p><p>Шаг в будущее</p>',
);
