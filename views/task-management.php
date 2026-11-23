<?php
/**
 * Task Management view (fragment loaded inside <main> by the portal shell).
 * Markup only: data is fetched by js/task-management.js from controllers/TaskController.php.
 */
$tskCsrf = (string) ($_SESSION['csrf_token'] ?? '');
?>
<link rel="stylesheet" href="css/task-management.css">

<section
    class="tsk-page"
    id="tskModule"
    data-endpoint="controllers/TaskController.php"
    data-csrf="<?= htmlspecialchars($tskCsrf, ENT_QUOTES, 'UTF-8') ?>"
>

    <!-- Page header -->
    <header class="tsk-header">
        <div class="tsk-header__text">
            <h1 class="tsk-title">Task Management</h1>
            <p class="tsk-subtitle">Assign, monitor, and manage SSC officer tasks and responsibilities.</p>
        </div>

        <button type="button" class="tsk-btn tsk-btn--primary" id="tskCreateBtn" hidden>
            <i class="fa-solid fa-plus"></i>
            <span>Create Task</span>
        </button>
    </header>

    <!-- Summary counts -->
    <div class="tsk-stats" id="tskStats">
        <div class="tsk-stat">
            <span class="tsk-stat__label">Total Tasks</span>
            <span class="tsk-stat__value" data-stat="total">0</span>
        </div>

        <div class="tsk-stat">
            <span class="tsk-stat__label">Pending</span>
            <span class="tsk-stat__value" data-stat="pending">0</span>
        </div>

        <div class="tsk-stat">
            <span class="tsk-stat__label">In Progress</span>
            <span class="tsk-stat__value" data-stat="in_progress">0</span>
        </div>

        <div class="tsk-stat">
            <span class="tsk-stat__label">Completed</span>
            <span class="tsk-stat__value" data-stat="completed">0</span>
        </div>

        <div class="tsk-stat tsk-stat--danger">
            <span class="tsk-stat__label">Overdue</span>
            <span class="tsk-stat__value" data-stat="overdue">0</span>
        </div>
    </div>

    <!-- Search and filters -->
    <div class="tsk-toolbar">
        <div class="tsk-search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input
                type="search"
                id="tskSearch"
                class="tsk-input"
                placeholder="Search task, ID or assigned officer"
                aria-label="Search tasks"
            >
        </div>

        <select id="tskFilterStatus" class="tsk-select" aria-label="Filter by status">
            <option value="">All Status</option>
            <option value="pending">Pending</option>
            <option value="in_progress">In Progress</option>
            <option value="completed">Completed</option>
            <option value="cancelled">Cancelled</option>
        </select>

        <select id="tskFilterPriority" class="tsk-select" aria-label="Filter by priority">
            <option value="">All Priorities</option>
            <option value="low">Low</option>
            <option value="medium">Medium</option>
            <option value="high">High</option>
            <option value="urgent">Urgent</option>
        </select>

        <select id="tskFilterAssignment" class="tsk-select" aria-label="Filter by assignment">
            <option value="">All Tasks</option>
            <option value="mine">My Tasks</option>
            <option value="by_me">Assigned by Me</option>
        </select>

        <select id="tskFilterDate" class="tsk-select" aria-label="Filter by due date">
            <option value="">All Dates</option>
            <option value="today">Due Today</option>
            <option value="upcoming">Upcoming</option>
            <option value="overdue">Overdue</option>
        </select>

        <select id="tskFilterCategory" class="tsk-select" aria-label="Filter by category">
            <option value="">All Categories</option>
        </select>

        <select id="tskFilterTerm" class="tsk-select" aria-label="Filter by academic term">
            <option value="">All Terms</option>
        </select>
    </div>

    <!-- Task table -->
    <div class="tsk-card tsk-table-card">
        <div class="tsk-table-wrap">
            <table class="tsk-table">
                <thead>
                    <tr>
                        <th>Task</th>
                        <th>Assigned To</th>
                        <th>Priority</th>
                        <th>Due Date</th>
                        <th>Status</th>
                        <th class="tsk-col-actions">Actions</th>
                    </tr>
                </thead>
                <tbody id="tskTableBody">
                    <tr>
                        <td colspan="6" class="tsk-empty">Loading tasks...</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <footer class="tsk-pagination">
            <span class="tsk-pagination__info" id="tskPageInfo">No tasks</span>

            <div class="tsk-pagination__controls">
                <button type="button" class="tsk-btn tsk-btn--outline" id="tskPrev" disabled>
                    <i class="fa-solid fa-chevron-left"></i>
                    <span>Previous</span>
                </button>

                <span class="tsk-pagination__page" id="tskPageLabel">Page 1 of 1</span>

                <button type="button" class="tsk-btn tsk-btn--outline" id="tskNext" disabled>
                    <span>Next</span>
                    <i class="fa-solid fa-chevron-right"></i>
                </button>
            </div>
        </footer>
    </div>

    <!-- Row "More" menu -->
    <div class="tsk-menu" id="tskMenu" role="menu" hidden></div>

    <!-- Create / edit modal -->
    <div class="tsk-modal" id="tskFormModal" aria-hidden="true">
        <div class="tsk-modal__dialog tsk-modal__dialog--wide" role="dialog" aria-modal="true" aria-labelledby="tskFormTitle">
            <header class="tsk-modal__header">
                <h2 class="tsk-modal__title" id="tskFormTitle">Create Task</h2>
                <button type="button" class="tsk-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <form id="tskForm" class="tsk-form" novalidate enctype="multipart/form-data">
                <input type="hidden" name="task_id" id="tskFId" value="">

                <div class="tsk-modal__body">

                    <h3 class="tsk-section-title">Task Information</h3>

                    <div class="tsk-grid">
                        <div class="tsk-field tsk-field--full">
                            <label for="tskFTitle">Task Title <span class="tsk-req">*</span></label>
                            <input type="text" id="tskFTitle" name="task_title" class="tsk-input" maxlength="255">
                            <small class="tsk-error" data-error-for="task_title"></small>
                        </div>

                        <div class="tsk-field tsk-field--full">
                            <label for="tskFDescription">Task Description <span class="tsk-req">*</span></label>
                            <textarea id="tskFDescription" name="task_description" class="tsk-input" rows="3"></textarea>
                            <small class="tsk-error" data-error-for="task_description"></small>
                        </div>

                        <div class="tsk-field">
                            <label for="tskFCategory">Task Category <span class="tsk-req">*</span></label>
                            <select id="tskFCategory" name="category_id" class="tsk-select">
                                <option value="">Select category</option>
                            </select>
                            <small class="tsk-error" data-error-for="category_id"></small>
                        </div>

                        <div class="tsk-field">
                            <label for="tskFPriority">Priority Level <span class="tsk-req">*</span></label>
                            <select id="tskFPriority" name="priority" class="tsk-select">
                                <option value="">Select priority</option>
                                <option value="low">Low</option>
                                <option value="medium">Medium</option>
                                <option value="high">High</option>
                                <option value="urgent">Urgent</option>
                            </select>
                            <small class="tsk-error" data-error-for="priority"></small>
                        </div>

                        <div class="tsk-field">
                            <label for="tskFStart">Start Date <span class="tsk-req">*</span></label>
                            <input type="date" id="tskFStart" name="start_date" class="tsk-input">
                            <small class="tsk-error" data-error-for="start_date"></small>
                        </div>

                        <div class="tsk-field">
                            <label for="tskFDue">Due Date <span class="tsk-req">*</span></label>
                            <input type="date" id="tskFDue" name="due_date" class="tsk-input">
                            <small class="tsk-error" data-error-for="due_date"></small>
                        </div>

                        <div class="tsk-field">
                            <label for="tskFDueTime">Due Time</label>
                            <input type="time" id="tskFDueTime" name="due_time" class="tsk-input">
                            <small class="tsk-error" data-error-for="due_time"></small>
                        </div>

                        <div class="tsk-field">
                            <label for="tskFTerm">Academic Term <span class="tsk-req">*</span></label>
                            <select id="tskFTerm" name="term_id" class="tsk-select">
                                <option value="">Select term</option>
                            </select>
                            <small class="tsk-error" data-error-for="term_id"></small>
                        </div>

                        <div class="tsk-field tsk-field--full">
                            <label for="tskFInstructions">Task Instructions</label>
                            <textarea id="tskFInstructions" name="task_instructions" class="tsk-input" rows="3"></textarea>
                        </div>
                    </div>

                    <h3 class="tsk-section-title">Assign Officers</h3>

                    <div class="tsk-assign">
                        <label class="tsk-check">
                            <input type="checkbox" id="tskUnassigned">
                            <span>Leave unassigned for now</span>
                        </label>

                        <input type="search" id="tskOfficerSearch" class="tsk-input" placeholder="Search officers" aria-label="Search officers">

                        <div class="tsk-officer-list" id="tskOfficerList"></div>
                        <small class="tsk-error" data-error-for="officers"></small>
                    </div>

                    <h3 class="tsk-section-title">Supporting Attachments</h3>

                    <div class="tsk-attachments">
                        <ul class="tsk-attach-list" id="tskFormAttachList"></ul>

                        <input
                            type="file"
                            id="tskFFiles"
                            name="attachments[]"
                            class="tsk-input"
                            multiple
                            accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.jpg,.jpeg,.png"
                        >
                        <small class="tsk-hint">PDF, Word, Excel, PowerPoint, JPG or PNG. Up to 5 files, 10 MB each.</small>
                        <small class="tsk-error" data-error-for="attachments"></small>
                    </div>
                </div>

                <footer class="tsk-modal__footer">
                    <button type="button" class="tsk-btn tsk-btn--outline" data-close>Cancel</button>
                    <button type="submit" class="tsk-btn tsk-btn--primary" id="tskSubmit">Create Task</button>
                </footer>
            </form>
        </div>
    </div>

    <!-- Details modal -->
    <div class="tsk-modal" id="tskViewModal" aria-hidden="true">
        <div class="tsk-modal__dialog tsk-modal__dialog--wide" role="dialog" aria-modal="true" aria-labelledby="tskViewTitle">
            <header class="tsk-modal__header">
                <h2 class="tsk-modal__title" id="tskViewTitle">Task Details</h2>
                <button type="button" class="tsk-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <div class="tsk-modal__body" id="tskViewBody"></div>

            <footer class="tsk-modal__footer">
                <button type="button" class="tsk-btn tsk-btn--outline" id="tskViewEdit" hidden>
                    <i class="fa-solid fa-pen"></i>
                    <span>Edit</span>
                </button>
                <button type="button" class="tsk-btn tsk-btn--outline" data-close>Close</button>
            </footer>
        </div>
    </div>

    <!-- Confirmation modal -->
    <div class="tsk-modal tsk-modal--top" id="tskConfirmModal" aria-hidden="true">
        <div class="tsk-modal__dialog tsk-modal__dialog--small" role="alertdialog" aria-modal="true" aria-labelledby="tskConfirmTitle">
            <header class="tsk-modal__header">
                <h2 class="tsk-modal__title" id="tskConfirmTitle">Confirm</h2>
            </header>

            <div class="tsk-modal__body">
                <p id="tskConfirmMessage"></p>
            </div>

            <footer class="tsk-modal__footer">
                <button type="button" class="tsk-btn tsk-btn--outline" id="tskConfirmNo">Cancel</button>
                <button type="button" class="tsk-btn tsk-btn--primary" id="tskConfirmYes">Confirm</button>
            </footer>
        </div>
    </div>

    <!-- Toasts -->
    <div class="tsk-toasts" id="tskToasts" aria-live="polite"></div>

</section>

<script src="js/task-management.js" defer></script>