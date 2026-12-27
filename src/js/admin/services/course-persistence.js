import { escapeHtml as esc } from '../modules/utils.js';
import { ajax } from './step-ajax.js';
import { createWriteQueue } from '../../common/write-queue.js';
import { courseStructure } from '../../common/course-structure.js';
import { showToast } from '../modules/toast.js';

/* global fs_lms_vars */
const acts = () => fs_lms_vars.ajax_actions;

/**
 * Фабрика модуля персистентности курс-билдера.
 * Изолирует таймеры автосейва, AJAX-сохранение и управление статусом.
 *
 * @param {{ courseId: number, mount: Element, state: object, onPublishToggle?: Function }} opts
 * @returns {{ setStatus, structurePayload, saveStructure, saveCourseMeta, scheduleStructure, scheduleCourseMeta, scheduleLessonMeta, togglePublish }}
 */
export function createPersistence( { courseId, mount, state, onPublishToggle } ) {
	let lessonMetaTimer = null;
	let structureTimer  = null;
	let courseMetaTimer = null;
	let lastStructure = Promise.resolve( true );
	const queue = createWriteQueue();

	function setStatus( text ) {
		const s = mount.querySelector( '[data-status]' );
		if ( s ) { s.innerHTML = `<span class="saved-dot"></span> ${ esc( text ) }`; }
	}

	function structurePayload() {
		return courseStructure( state.course.modules );
	}

	// All structure mutations share one queue and use the revision of the last acknowledged write.
	function mutateStructure( operation ) {
		const result = queue( async () => {
			const data = await operation( state.course.structure_revision );
			if ( data?.structure_revision ) state.course.structure_revision = data.structure_revision;
			return data;
		} );
		lastStructure = result.then( () => true, () => false );
		return result;
	}

	function saveStructure( okMsg ) {
		clearTimeout( structureTimer );
		structureTimer = null;
		return mutateStructure( revision => ajax( acts().saveCourseStructure, {
			course_id: courseId, modules: structurePayload(), expected_structure_revision: revision,
		} ) ).then( () => {
			setStatus( 'Все изменения сохранены' );
			if ( okMsg ) showToast( okMsg, 'success' );
			const mc = mount.querySelector( '[data-module-count]' );
			const lc = mount.querySelector( '[data-lesson-count]' );
			if ( mc ) mc.textContent = state.course.modules.length;
			if ( lc ) lc.textContent = state.course.modules.reduce( ( n, m ) => n + m.lessons.length, 0 );
			return true;
		} ).catch( msg => {
			setStatus( 'Ошибка сохранения' );
			showToast( msg, 'error' );
			return false;
		} );
	}

	function scheduleStructure() {
		setStatus( 'Изменения…' );
		clearTimeout( structureTimer );
		structureTimer = setTimeout( () => saveStructure(), 800 );
	}

	function flushStructure() {
		return structureTimer ? saveStructure() : lastStructure;
	}

	function saveCourseMeta() {
		const payload = {
			course_id: courseId,
			title:     state.course.title,
			status:    state.course.status || 'draft',
		};
		if ( state.course.author_id )    { payload.author_id    = state.course.author_id; }
		// 0 — «снять аватар»: отправляем и ноль, не только положительный ID.
		if ( Number.isInteger( state.course.thumbnail_id ) ) { payload.thumbnail_id = state.course.thumbnail_id; }
		return ajax( acts().saveCourseMeta, payload )
			.then( ( data ) => {
				setStatus( 'Все изменения сохранены' );
				return data;
			} )
			.catch( ( msg ) => { setStatus( 'Ошибка сохранения' ); showToast( msg, 'error' ); throw msg; } );
	}

	function scheduleCourseMeta() {
		setStatus( 'Изменения…' );
		clearTimeout( courseMetaTimer );
		courseMetaTimer = setTimeout( () => saveCourseMeta(), 800 );
	}

	function scheduleLessonMeta( lesson ) {
		setStatus( 'Изменения…' );
		clearTimeout( lessonMetaTimer );
		lessonMetaTimer = setTimeout( () => {
			ajax( acts().updateLessonMeta, { lesson_id: lesson.id, course_id: courseId, title: lesson.title, published: lesson.published ? '1' : '' } )
				.then( () => setStatus( 'Все изменения сохранены' ) )
				.catch( ( msg ) => { setStatus( 'Ошибка сохранения' ); showToast( msg, 'error' ); } );
		}, 800 );
	}

	function togglePublish( lesson ) {
		lesson.published = ! lesson.published;
		if ( onPublishToggle ) { onPublishToggle(); }
		ajax( acts().updateLessonMeta, { lesson_id: lesson.id, course_id: courseId, title: lesson.title, published: lesson.published ? '1' : '' } )
			.then( () => showToast( lesson.published ? 'Урок опубликован' : 'Урок снят с публикации', 'success' ) )
			.catch( ( msg ) => showToast( msg, 'error' ) );
	}

	return { setStatus, structurePayload, saveStructure, mutateStructure, flushStructure, saveCourseMeta, scheduleStructure, scheduleCourseMeta, scheduleLessonMeta, togglePublish };
}
