<?php

declare( strict_types=1 );


namespace Inc\Enums\Wp;

enum MetaKeys: string {

	case EncPassword = "fs_lms_enc_password";
	case PersonID = "fs_lms_person_id";
	case UserStatus = "fs_lms_user_status";
	/** Последний запрос преподавателя к сайту (местное время, mysql) — «Преподавателя нет на месте». */
	case LastOpenedLessonPrefix = "fs_lms_last_opened_lesson_";
	case LastSeenAt = "fs_lms_last_seen_at";
	/** Раскладка главной ученика/родителя («Кастомизация»): порядок секций и набор плиток (JSON-массив). */
	case HomeLayout = "fs_lms_home_layout";
	/** Штатное хранилище токенов WordPress. */
	case SessionTokens = "session_tokens";

}
