import { mountLegacySelectPickers } from './legacy-select-picker.js';
import { closePopconfirmWithin } from '../../common/components/popconfirm.js';
import { CopyButton } from '../../common/components/copy-button.js';
import { mountActionBar } from './action-bar.js';
import { bindUserDirectoryScope, unbindUserDirectoryScope } from '../../admin/modules/user-directory-scope.js';
import { ApplicationsTable } from '../../admin/services/tables/applications-table.js';
import { StudentsTable } from '../../admin/services/tables/students-table.js';
import { ParentsTable } from '../../admin/services/tables/parents-table.js';
import { ArchiveTable } from '../../admin/services/tables/archive-table.js';
import { ApplicationModalManager } from '../../admin/managers/enrollment/applications/application-modal-manager.js';
import { ApplicationReviewModalManager } from '../../admin/managers/enrollment/applications/application-review-modal-manager.js';
import { ApplicationEnrollmentModalManager } from '../../admin/managers/enrollment/applications/application-enrollment-modal-manager.js';
import { TrialAccessModalManager } from '../../admin/managers/enrollment/applications/trial-access-modal-manager.js';
import { StudentPersonModalManager } from '../../admin/managers/enrollment/person/student-person-modal-manager.js';
import { ParentPersonModalManager } from '../../admin/managers/enrollment/person/parent-person-modal-manager.js';
import { StudentTransferManager } from '../../admin/managers/enrollment/student-transfer-manager.js';
import { ExpelModalManager } from '../../admin/managers/enrollment/expel-modal-manager.js';
import { ArchiveViewModalManager } from '../../admin/managers/enrollment/archive-view-modal-manager.js';
import { HardDeleteStudentService } from '../../admin/services/hard-delete-student-service.js';
import { ExamGuestFlags } from '../../admin/services/exam-guest-flags.js';
import { ExamGuestLink } from '../../admin/services/exam-guest-link.js';
import { ApplicationModal } from '../../admin/modals/enrollment/applications/application-modal.js';
import { ApplicationReviewModal } from '../../admin/modals/enrollment/applications/application-review-modal.js';
import { ApplicationEnrollmentModal } from '../../admin/modals/enrollment/applications/application-enrollment-modal.js';
import { ApplicationViewModal } from '../../admin/modals/enrollment/applications/application-view-modal.js';
import { TrialAccessModal } from '../../admin/modals/enrollment/applications/trial-access-modal.js';
import { SelectParentModal } from '../../admin/modals/enrollment/select-parent-modal.js';
import { StudentPersonModal } from '../../admin/modals/enrollment/person/student-person-modal.js';
import { ParentPersonModal } from '../../admin/modals/enrollment/person/parent-person-modal.js';
import { ExpelModal } from '../../admin/modals/enrollment/expel-modal.js';
import { ArchiveViewModal } from '../../admin/modals/enrollment/archive-view-modal.js';
import { RestoreArchiveModal } from '../../admin/modals/enrollment/restore-archive-modal.js';
import { ConfirmModal } from '../../admin/modals/confirm-modal.js';
import { AlertModal } from '../../admin/modals/alert-modal.js';
import { PiiExportModal } from '../../admin/modals/pii-export-modal.js';

import { GroupModal } from '../../admin/modals/enrollment/group-modal.js';
import { GroupModalManager } from '../../admin/managers/enrollment/group-modal-manager.js';
import { GroupsTable } from '../../admin/services/tables/groups-table.js';
import { PrintCenter } from '../../admin/services/print-center.js';

const $ = window.jQuery;
const bulkBars = {
    'tab-2': { rows: '.js-student-cb', all: '#js-select-all-students', select: '#js-bulk-action', apply: '#js-bulk-apply' },
    'tab-3': { rows: '.js-parent-cb', all: '#js-select-all-parents', select: '#js-parents-bulk-action', apply: '#js-parents-bulk-apply' },
    'tab-5': { rows: '.js-archive-cb', all: '#js-select-all-archive', select: '#js-archive-bulk-action', apply: '#js-archive-bulk-apply' },
};
const panels = {
    groups: [GroupModalManager, GroupsTable],
    print: [PrintCenter],
    'tab-1': [ApplicationsTable, ApplicationModalManager, ApplicationReviewModalManager, ApplicationEnrollmentModalManager, ApplicationViewModal, SelectParentModal, TrialAccessModalManager],
    'tab-2': [StudentsTable, StudentPersonModalManager, StudentTransferManager, ExpelModalManager, HardDeleteStudentService],
    'tab-3': [ParentsTable, ParentPersonModalManager],
    'tab-5': [ArchiveViewModalManager, ArchiveTable, HardDeleteStudentService],
    'tab-7': [TrialAccessModalManager, ExamGuestLink, ExamGuestFlags],
};
const modals = [GroupModal, ApplicationModal, ApplicationReviewModal, ApplicationEnrollmentModal, ApplicationViewModal, TrialAccessModal, SelectParentModal, StudentPersonModal, ParentPersonModal, ExpelModal, ArchiveViewModal, RestoreArchiveModal, ConfirmModal, AlertModal, PiiExportModal];
const widgets = [...new Set([...Object.values(panels).flat(), ...modals])];

function resetWidgets() {
    for (const widget of widgets) {
        if ('_initialized' in widget) widget._initialized = false;
        if ('_eventsBound' in widget) widget._eventsBound = false;
        for (const key of Object.keys(widget)) {
            if (key.startsWith('$')) widget[key] = null;
            if (key.endsWith('Callbacks') || key.endsWith('Cbs')) widget[key] = [];
        }
    }
}

/** Only the active panel's handlers exist; legacy controls keep their original AJAX contracts. */
export function mountUserPanel(root, tab, runtime, onRefresh) {
    Object.assign(window.fs_lms_vars, runtime.global);
    Object.assign(window.fs_lms_applications_vars, runtime.app);
    const requests = new Set();
    let externalActions = 0;
    let disposed = false;
    let refreshPending = false;
    let timer;
    let destroyBar;
    let destroyCopy;
    const destroyPickers = [];
    function maybeRefresh() {
        if (!refreshPending || requests.size || externalActions || disposed || timer) return;
        // Let closeModal finish and its callbacks run before remount.
        timer = setTimeout(() => {
            timer = undefined;
            if (disposed || requests.size || externalActions) return;
            if (root.querySelector('.fs-manage-drawer.is-closing')) { maybeRefresh(); return; }
            onRefresh();
        }, 260);
    }
    const scope = {
        root,
        refresh() { refreshPending = true; maybeRefresh(); },
        beginAction() { externalActions++; return () => { externalActions--; maybeRefresh(); }; },
    };
    const blockDuringRefresh = event => {
        if (!refreshPending) return;
        event.preventDefault();
        event.stopImmediatePropagation();
    };
    root.addEventListener('click', blockDuringRefresh, true);
    root.addEventListener('submit', blockDuringRefresh, true);
    bindUserDirectoryScope(scope);
    const $document = $(document);
    $document.on('ajaxSend.fsManageUsers', (_event, xhr) => requests.add(xhr));
    $document.on('ajaxComplete.fsManageUsers', (_event, xhr) => { requests.delete(xhr); maybeRefresh(); });
    function destroy() {
        disposed = true;
        closePopconfirmWithin(root);
        destroyBar?.();
        destroyCopy?.();
        destroyPickers.forEach(destroy => destroy());
        clearTimeout(timer);
        $document.off('.fsManageUsers');
        unbindUserDirectoryScope(scope);
        root.removeEventListener('click', blockDuringRefresh, true);
        root.removeEventListener('submit', blockDuringRefresh, true);
        // Remove delegated and direct jQuery handlers on this fragment, including modal callbacks.
        $(root).remove();
        document.documentElement.classList.remove('modal-open');
        document.documentElement.style.removeProperty('--scrollbar-width');
        if (tab === 'print') PrintCenter.destroy();
        resetWidgets();
    }
    try {
        // These existing large forms retain their handlers and modal lifecycle; only the drawer presentation changes.
        for (const modal of root.querySelectorAll('#fs-lms-group-modal, #fs-group-students-modal, #fs-student-person-modal, #fs-parent-person-modal, #fs-archive-view-modal, #fs-application-modal, #fs-application-review-modal, #fs-application-view-modal, #fs-application-enrollment-modal')) {
            modal.classList.add('fs-manage-drawer');
        }
        for (const close of root.querySelectorAll('.fs-lms-modal-close:not([aria-label])')) close.setAttribute('aria-label', 'Закрыть');
        destroyCopy = CopyButton.init(root, { svgIcons: true });
        AlertModal.init();
        ConfirmModal.init();
        if (root.querySelector('#fs-lms-pii-export-modal')) PiiExportModal.init();
        for (const widget of panels[tab] || []) {
            if (widget === GroupModalManager && !root.querySelector('#fs-lms-group-modal')) continue;
            if (widget === StudentTransferManager && !root.querySelector('#fs-transfer-student')) continue;
            widget.init();
        }
        for (const form of root.querySelectorAll('#fs-transfer-student, #fs-expel-modal, #fs-trial-access-modal, .fs-lms-exam-guests .fs-logs-filters')) {
            destroyPickers.push(mountLegacySelectPickers(form));
        }
        if (bulkBars[tab]) destroyBar = mountActionBar(root, { ...bulkBars[tab], canRun: () => !requests.size && !externalActions && !refreshPending });
    } catch (error) { destroy(); throw error; }
    return { destroy, canLeave: () => !requests.size && !externalActions && !refreshPending && !root.querySelector('.fs-lms-modal:not(.hidden)') };
}
