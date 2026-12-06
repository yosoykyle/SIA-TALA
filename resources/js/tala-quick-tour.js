import { driver } from "driver.js";

const TOUR_VERSION = "1";

let activeDriver = null;
let lastReturnFocusEl = null;
let dialogKeydownHandler = null;
let srLiveRegion = null;

function getInviteElement() {
    return document.querySelector("[data-tala-quick-tour]");
}

function getStorageKey(invite) {
    const userId = invite?.dataset.tourUserId;
    const role = invite?.dataset.tourRole || "student";
    const version = invite?.dataset.tourVersion || TOUR_VERSION;

    if (!userId) {
        return null;
    }

    return `tala.quick_tour.v${version}.${userId}.${role}`;
}

function readPreference(key) {
    if (!key) {
        return null;
    }

    try {
        return window.localStorage.getItem(key);
    } catch {
        return null;
    }
}

function writePreference(key, value) {
    if (!key) {
        return;
    }

    try {
        window.localStorage.setItem(key, value);
    } catch {
        // Storage unavailable; keep ordinary workspace usable without throwing.
    }
}

function hideInvite(invite) {
    if (invite) {
        invite.hidden = true;
    }
}

function syncInviteVisibility() {
    const invite = getInviteElement();
    if (!invite) {
        return;
    }

    const key = getStorageKey(invite);
    const saved = readPreference(key);
    invite.hidden = Boolean(saved);
}

function isTargetVisible(selector) {
    const el = document.querySelector(selector);
    if (!(el instanceof Element)) {
        return null;
    }

    const sidebar = el.closest("#fi-main-sidebar");
    if (sidebar && window.innerWidth < 1024 && !sidebar.classList.contains("fi-sidebar-open")) {
        return null;
    }

    const style = window.getComputedStyle(el);
    if (style.display === "none" || style.visibility === "hidden") {
        return null;
    }

    const rect = el.getBoundingClientRect();
    if (rect.width <= 0 || rect.height <= 0) {
        return null;
    }

    return el;
}

export const ROLE_STEP_DEFINITIONS = {
    student: [
        {
            selector: '[data-tala-workspace="student"] [data-tala-brand-person]',
            allowCenteredFallback: true,
            popover: {
                title: "Student Hub workspace",
                description:
                    "Your signed-in name and Student Number stay visible in the header across every Student Hub page.",
                side: "bottom",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href$="/student"]',
            desktopOnly: true,
            popover: {
                title: "Overview",
                description:
                    "Start on Overview for priority notices, term fee reminders, enrollment status, and curriculum progress.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/student/schedule"]',
            desktopOnly: true,
            popover: {
                title: "Class schedule",
                description:
                    "Open your class timetable, room assignments, academic calendar, and printable schedule.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/student/enrollment"]',
            desktopOnly: true,
            popover: {
                title: "Enrollment",
                description:
                    "Review proposed subjects, confirm registration, and view your Certificate of Registration (COR).",
                side: "right",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/student/academics"]',
            desktopOnly: true,
            popover: {
                title: "Grades",
                description:
                    "Check your released grades, Term GPA, Cumulative GWA, and your curriculum study plan.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/student/finance"]',
            desktopOnly: true,
            popover: {
                title: "Fees and payments",
                description:
                    "View upcoming due dates, Campus Cashier hours, payment channels, and your Statement of Account.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: ".fi-layout-sidebar-toggle-btn, .fi-topbar-open-sidebar-btn",
            mobileOnly: true,
            allowCenteredFallback: true,
            popover: {
                title: "Student Hub navigation",
                description:
                    "Use the menu button to switch between Overview, Class schedule, Enrollment, Grades, and Fees and payments.",
                side: "bottom",
                align: "start",
            },
        },
        {
            selector: "[data-tala-topbar-notifications]",
            mobileOnly: true,
            allowCenteredFallback: true,
            popover: {
                title: "Notifications",
                description:
                    "Tap the bell icon anytime to open your inbox and read recent updates without opening the navigation drawer.",
                side: "bottom",
                align: "end",
            },
        },
        {
            selector: "#fi-main-content",
            popover: {
                title: "Workspace & primary actions",
                description:
                    "Your highest-priority next step, term status, and summary cards appear directly in the main workspace.",
                side: "top",
                align: "center",
            },
        },
        {
            selector: ".fi-user-menu-trigger",
            desktopOnly: true,
            allowCenteredFallback: true,
            popover: {
                title: "Profile & Quick tour",
                description:
                    "Open your account menu anytime for Student profile, Account & security, appearance options, or to replay this Quick tour.",
                side: "top",
                align: "start",
            },
        },
        {
            selector: "[data-tala-topbar-account]",
            mobileOnly: true,
            allowCenteredFallback: true,
            popover: {
                title: "Profile & account",
                description:
                    "Tap your account icon in the top bar for Student profile, Account & security, Quick tour, or Sign out.",
                side: "bottom",
                align: "end",
            },
        },
    ],
    applicant: [
        {
            selector: ".tala-applicant-topbar [data-tala-brand-person]",
            allowCenteredFallback: true,
            popover: {
                title: "Applicant Portal",
                description:
                    "Your signed-in applicant identity and current time stay visible in the top bar across every step.",
                side: "bottom",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href$="/applicant"]',
            desktopOnly: true,
            popover: {
                title: "Application status",
                description:
                    "See where your application is, what to do next, and the dates that matter.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/applicant/application"], .fi-sidebar-nav a[href*="/applicant/submission-receipt"]',
            desktopOnly: true,
            popover: {
                title: "My application",
                description:
                    "Fill in the application form, check your documents, and find your receipts and activity.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: ".fi-layout-sidebar-toggle-btn, .fi-topbar-open-sidebar-btn",
            mobileOnly: true,
            allowCenteredFallback: true,
            popover: {
                title: "Applicant navigation",
                description:
                    "Use the menu button for Application status and My application.",
                side: "bottom",
                align: "start",
            },
        },
        {
            selector: "[data-tala-topbar-notifications]",
            mobileOnly: true,
            allowCenteredFallback: true,
            popover: {
                title: "Notifications",
                description:
                    "Tap the bell to read admissions updates from the Registrar without opening the menu.",
                side: "bottom",
                align: "end",
            },
        },
        {
            selector: "#fi-main-content",
            popover: {
                title: "Application workspace",
                description:
                    "Your next step, requirements, and deadlines appear here first.",
                side: "top",
                align: "center",
            },
        },
        {
            selector: ".fi-user-menu-trigger",
            desktopOnly: true,
            allowCenteredFallback: true,
            popover: {
                title: "Account",
                description:
                    "Open your account menu for Profile settings, appearance, or to replay this Quick tour.",
                side: "top",
                align: "start",
            },
        },
        {
            selector: "[data-tala-topbar-account]",
            mobileOnly: true,
            allowCenteredFallback: true,
            popover: {
                title: "Account",
                description:
                    "Tap your account icon for Profile, Quick tour, or Sign out.",
                side: "bottom",
                align: "end",
            },
        },
    ],
    faculty: [
        {
            selector: '[data-tala-workspace="faculty"] [data-tala-brand-person]',
            allowCenteredFallback: true,
            popover: {
                title: "Faculty Workspace",
                description:
                    "Your signed-in faculty identity stays visible in the header across your teaching pages.",
                side: "bottom",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/admin/faculty-overview"]',
            desktopOnly: true,
            popover: {
                title: "Overview",
                description:
                    "Start on Overview for priority Needs your action items, active term status, and your Weekly schedule.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/admin/faculty-schedule"]',
            desktopOnly: true,
            popover: {
                title: "My schedule",
                description:
                    "Review your official teaching schedule in Week or List view, use Filters, and check room assignments and exam dates.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/admin/faculty-academic-calendar"]',
            desktopOnly: true,
            popover: {
                title: "Academic calendar",
                description:
                    "Check active enrollment, adjustment, exam, and grade entry windows alongside your approved teaching hours.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/admin/my-availability"]',
            desktopOnly: true,
            popover: {
                title: "My availability",
                description:
                    "Submit your preferred teaching hours for term scheduling, or send a change request to the Registrar after publication.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/admin/faculty-grade-roster"]',
            desktopOnly: true,
            popover: {
                title: "Class list & grades",
                description:
                    "Filter your assigned classes, enter student grades, print or export class lists, import spreadsheets, and manage INC follow-ups.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: ".fi-layout-sidebar-toggle-btn, .fi-topbar-open-sidebar-btn",
            mobileOnly: true,
            allowCenteredFallback: true,
            popover: {
                title: "Faculty navigation",
                description:
                    "Use the menu button to open Overview, My schedule, Academic calendar, My availability, and Class list & grades.",
                side: "bottom",
                align: "start",
            },
        },
        {
            selector: '[aria-labelledby="faculty-needs-action-heading"]',
            popover: {
                title: "Needs your action",
                description:
                    "Priority items that need your attention—such as availability submissions, overdue class grades, or open INC follow-ups—appear here first.",
                side: "bottom",
                align: "start",
            },
        },
        {
            selector: ".tala-faculty-overview-calendar",
            popover: {
                title: "Weekly schedule",
                description:
                    "Preview your weekly teaching timetable here, or jump to Academic calendar and your full schedule.",
                side: "top",
                align: "center",
            },
        },
        {
            selector: ".tala-schedule-work",
            popover: {
                title: "Official teaching schedule",
                description:
                    "Switch between Week and List views or open Filters to narrow your classes by day, subject, or room.",
                side: "top",
                align: "center",
            },
        },
        {
            selector: ".tala-faculty-calendar-windows",
            popover: {
                title: "Academic windows",
                description:
                    "Track active and upcoming Registrar windows—including grade entry deadlines—alongside your approved teaching hours.",
                side: "left",
                align: "start",
            },
        },
        {
            selector: ".tala-availability-card",
            popover: {
                title: "Availability & change requests",
                description:
                    "Choose when you can teach and save your availability, or request a change from the Registrar once the timetable is published.",
                side: "top",
                align: "center",
            },
        },
        {
            selector: ".faculty-class-worklist .fi-ta",
            popover: {
                title: "Your classes",
                description:
                    "Use Search and Filters to find a class, click Enter grades to encode results, or open More to print or export the class list.",
                side: "top",
                align: "center",
            },
        },
        {
            selector: ".faculty-roster-detail-shell .fi-ta, .faculty-roster-detail-shell .faculty-grade-sheet-card",
            popover: {
                title: "Class grade sheet",
                description:
                    "Enter student grades inline (auto-saved as a draft), search or filter students, use Class list to print or export, or open Import grades.",
                side: "top",
                align: "center",
            },
        },
        {
            selector: ".tala-import-workspace",
            popover: {
                title: "Import grades wizard",
                description:
                    "Upload your Excel or CSV grade sheet, map columns to student numbers and final results, and review before applying to your draft.",
                side: "top",
                align: "center",
            },
        },
        {
            selector: "#fi-main-content",
            popover: {
                title: "Teaching workspace",
                description:
                    "Your current term status, schedules, availability, and class grading tools appear in the main workspace.",
                side: "top",
                align: "center",
            },
        },
        {
            selector: ".fi-user-menu-trigger",
            allowCenteredFallback: true,
            popover: {
                title: "Profile & Quick tour",
                description:
                    "Open your account menu anytime for Profile settings, workspace switching (if assigned), or to replay this Quick tour.",
                side: "top",
                align: "start",
            },
        },
    ],
    registrar: [
        {
            selector: ".tala-registrar-topbar [data-tala-brand-person]",
            allowCenteredFallback: true,
            popover: {
                title: "Registrar Workspace",
                description:
                    "Your signed-in Registrar identity stays visible in the header across admissions, enrollment, and academic setup.",
                side: "bottom",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/admin/admissions"]',
            desktopOnly: true,
            popover: {
                title: "Admissions",
                description:
                    "Review incoming applications, request missing requirements, and clear applicants for enrollment.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/admin/enrollments"]',
            desktopOnly: true,
            popover: {
                title: "Students & Enrollment",
                description:
                    "Manage term enrollments, registration status, and student records across active terms.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/admin/grades-and-completion"]',
            desktopOnly: true,
            popover: {
                title: "Students Record",
                description:
                    "Verify submitted class grades, INC corrections, lifecycle changes, and transcript requests.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/admin/catalog-curricula-workbench"]',
            desktopOnly: true,
            popover: {
                title: "Academic setup",
                description:
                    "Configure Programs & Curricula, School Resources, Term Planning, and Admission cycles.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: ".fi-layout-sidebar-toggle-btn, .fi-topbar-open-sidebar-btn",
            mobileOnly: true,
            allowCenteredFallback: true,
            popover: {
                title: "Registrar navigation",
                description:
                    "Use the menu button to switch between Learner work queues and Academic setup tools.",
                side: "bottom",
                align: "start",
            },
        },
        {
            selector: "#fi-main-content",
            popover: {
                title: "Queue & setup workspace",
                description:
                    "Active queues, filters, and record actions appear directly in the main workspace.",
                side: "top",
                align: "center",
            },
        },
        {
            selector: ".fi-user-menu-trigger",
            allowCenteredFallback: true,
            popover: {
                title: "Profile & Quick tour",
                description:
                    "Open your account menu anytime for Profile settings, workspace switching (if assigned), or to replay this Quick tour.",
                side: "top",
                align: "start",
            },
        },
    ],
    accounting: [
        {
            selector: '[data-tala-workspace="accounting"] [data-tala-brand-person]',
            allowCenteredFallback: true,
            popover: {
                title: "Accounting Workspace",
                description:
                    "Your signed-in Accounting identity stays visible in the header across student accounts and finance setup.",
                side: "bottom",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/admin/enrollments"]',
            desktopOnly: true,
            popover: {
                title: "Overview & Student accounts",
                description:
                    "Review assessment queues, verify uploaded payment receipts, and track unpaid student balances.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/admin/fee-plans"]',
            desktopOnly: true,
            popover: {
                title: "Fee plans",
                description:
                    "Configure tuition and miscellaneous fee plans applied to student term assessments.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/admin/payment-channels"]',
            desktopOnly: true,
            popover: {
                title: "Payment channels",
                description:
                    "Manage bank transfer accounts, e-wallet details, and Campus Cashier hours shown to students.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: ".fi-layout-sidebar-toggle-btn, .fi-topbar-open-sidebar-btn",
            mobileOnly: true,
            allowCenteredFallback: true,
            popover: {
                title: "Accounting navigation",
                description:
                    "Use the menu button to access Overview, Student accounts, Fee plans, and Payment channels.",
                side: "bottom",
                align: "start",
            },
        },
        {
            selector: "#fi-main-content",
            popover: {
                title: "Finance & verification actions",
                description:
                    "Pending receipts, assessment reviews, and account ledgers appear in the main workspace.",
                side: "top",
                align: "center",
            },
        },
        {
            selector: ".fi-user-menu-trigger",
            allowCenteredFallback: true,
            popover: {
                title: "Profile & Quick tour",
                description:
                    "Open your account menu anytime for Profile settings, workspace switching (if assigned), or to replay this Quick tour.",
                side: "top",
                align: "start",
            },
        },
    ],
    "academic-head": [
        {
            selector: '[data-tala-workspace="academic-head"] [data-tala-brand-person]',
            allowCenteredFallback: true,
            popover: {
                title: "Academic Head Workspace",
                description:
                    "Your signed-in Academic Head identity stays visible in the header across oversight reviews.",
                side: "bottom",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/admin/academic-approvals"]',
            desktopOnly: true,
            popover: {
                title: "Academic Oversight",
                description:
                    "Review and approve term calendars, curricula, class schedules, and academic readiness items.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: ".fi-layout-sidebar-toggle-btn, .fi-topbar-open-sidebar-btn",
            mobileOnly: true,
            allowCenteredFallback: true,
            popover: {
                title: "Academic Head navigation",
                description:
                    "Use the menu button to open Academic Oversight and term-level review views.",
                side: "bottom",
                align: "start",
            },
        },
        {
            selector: "#fi-main-content",
            popover: {
                title: "Approvals & oversight",
                description:
                    "Pending academic approvals, readiness checks, and review actions appear directly in the main workspace.",
                side: "top",
                align: "center",
            },
        },
        {
            selector: ".fi-user-menu-trigger",
            allowCenteredFallback: true,
            popover: {
                title: "Profile & Quick tour",
                description:
                    "Open your account menu anytime for Profile settings, workspace switching (if assigned), or to replay this Quick tour.",
                side: "top",
                align: "start",
            },
        },
    ],
    "system-super-admin": [
        {
            selector: '[data-tala-workspace="system-admin"] [data-tala-brand-person]',
            allowCenteredFallback: true,
            popover: {
                title: "System Administrator Workspace",
                description:
                    "Your signed-in System Administrator identity stays visible in the header across system tools.",
                side: "bottom",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/admin/users"]',
            desktopOnly: true,
            popover: {
                title: "Users & Access",
                description:
                    "Manage user accounts, role assignments, multi-role access, and accounts needing attention.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/admin/public-content"]',
            desktopOnly: true,
            popover: {
                title: "Public Content",
                description:
                    "Publish and maintain public announcements and FAQ entries shown on the portal.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/admin/system-health"]',
            desktopOnly: true,
            popover: {
                title: "System Health",
                description:
                    "Monitor local readiness checks, queue status, and operational diagnostics.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: '.fi-sidebar-nav a[href*="/admin/governance-audit"]',
            desktopOnly: true,
            popover: {
                title: "Governance & Audit",
                description:
                    "Inspect audit logs, security events, and governance records across the system.",
                side: "right",
                align: "start",
            },
        },
        {
            selector: ".fi-layout-sidebar-toggle-btn, .fi-topbar-open-sidebar-btn",
            mobileOnly: true,
            allowCenteredFallback: true,
            popover: {
                title: "System Admin navigation",
                description:
                    "Use the menu button to open Users & Access, Public Content, System Health, and Governance & Audit.",
                side: "bottom",
                align: "start",
            },
        },
        {
            selector: "#fi-main-content",
            popover: {
                title: "Administration workspace",
                description:
                    "User queues, content editors, diagnostics, and audit tables appear in the main workspace.",
                side: "top",
                align: "center",
            },
        },
        {
            selector: ".fi-user-menu-trigger",
            allowCenteredFallback: true,
            popover: {
                title: "Profile & Quick tour",
                description:
                    "Open your account menu anytime for Profile settings, workspace switching (if assigned), or to replay this Quick tour.",
                side: "top",
                align: "start",
            },
        },
    ],
};

export function buildSteps(role) {
    const isDesktop = window.innerWidth >= 1024;
    const candidates = ROLE_STEP_DEFINITIONS[role] || ROLE_STEP_DEFINITIONS.student;
    const resolved = [];

    for (const candidate of candidates) {
        if (candidate.desktopOnly && !isDesktop) {
            continue;
        }
        if (candidate.mobileOnly && isDesktop) {
            continue;
        }

        const targetEl = candidate.selector ? isTargetVisible(candidate.selector) : null;
        if (targetEl) {
            resolved.push({
                element: targetEl,
                popover: candidate.popover,
            });
        } else if (candidate.allowCenteredFallback) {
            resolved.push({
                popover: candidate.popover,
            });
        }
    }

    return resolved;
}

function ensureLiveRegion() {
    if (srLiveRegion && document.body.contains(srLiveRegion)) {
        return srLiveRegion;
    }

    srLiveRegion = document.createElement("div");
    srLiveRegion.id = "tala-quick-tour-sr-status";
    srLiveRegion.className = "fi-sr-only";
    srLiveRegion.setAttribute("role", "status");
    srLiveRegion.setAttribute("aria-live", "polite");
    srLiveRegion.setAttribute("aria-atomic", "true");
    document.body.appendChild(srLiveRegion);

    return srLiveRegion;
}

function detachDialogTrap() {
    if (dialogKeydownHandler) {
        document.removeEventListener("keydown", dialogKeydownHandler, true);
        dialogKeydownHandler = null;
    }
}

function enhancePopoverAccessibility(popover) {
    const wrapper = popover?.wrapper;
    if (!wrapper) {
        return;
    }

    const titleId = "tala-driver-popover-title";
    const descId = "tala-driver-popover-desc";

    if (popover.title) {
        popover.title.id = titleId;
    }
    if (popover.description) {
        popover.description.id = descId;
    }

    wrapper.setAttribute("role", "dialog");
    wrapper.setAttribute("aria-modal", "true");
    wrapper.setAttribute("aria-labelledby", titleId);
    wrapper.setAttribute("aria-describedby", descId);

    if (popover.closeButton) {
        popover.closeButton.textContent = "Close";
        popover.closeButton.setAttribute("aria-label", "Close");
        popover.closeButton.setAttribute("title", "Close");
    }

    detachDialogTrap();
    dialogKeydownHandler = (event) => {
        if (event.key !== "Tab") {
            return;
        }

        const focusables = Array.from(
            wrapper.querySelectorAll('button:not([disabled]):not(.driver-popover-btn-disabled), [href], [tabindex]:not([tabindex="-1"])'),
        ).filter((el) => el instanceof HTMLElement && el.offsetParent !== null);

        if (focusables.length === 0) {
            return;
        }

        const first = focusables[0];
        const last = focusables[focusables.length - 1];

        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    };
    document.addEventListener("keydown", dialogKeydownHandler, true);

    const live = ensureLiveRegion();
    const titleText = popover.title?.textContent?.trim() || "";
    const progressText = popover.progress?.textContent?.trim() || "";
    const descText = popover.description?.textContent?.trim() || "";
    live.textContent = [titleText, progressText, descText].filter(Boolean).join(". ");
}

export function startTour(returnFocusEl = null, roleOverride = null) {
    if (activeDriver) {
        try {
            activeDriver.destroy();
        } catch {
            // Ignore cleanup errors.
        }
        activeDriver = null;
    }

    const invite = getInviteElement();
    const role = roleOverride || invite?.dataset.tourRole || "student";
    const steps = buildSteps(role);
    if (steps.length === 0) {
        return;
    }

    const storageKey = getStorageKey(invite);
    lastReturnFocusEl = returnFocusEl instanceof HTMLElement ? returnFocusEl : document.activeElement;

    const reducedMotion = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    let shouldPersistPreference = false;

    activeDriver = driver({
        steps,
        animate: !reducedMotion,
        smoothScroll: !reducedMotion,
        allowClose: true,
        allowKeyboardControl: true,
        showProgress: true,
        progressText: "Step {{current}} of {{total}}",
        nextBtnText: "Next",
        prevBtnText: "Previous",
        doneBtnText: "Finish",
        popoverClass: "tala-driver-popover",
        stagePadding: 6,
        stageRadius: 10,
        onPopoverRender: (popover) => {
            enhancePopoverAccessibility(popover);
        },
        onNextClick: (_element, _step, { driver: instance }) => {
            if (!instance.hasNextStep()) {
                shouldPersistPreference = true;
                instance.destroy();
                return;
            }
            instance.moveNext();
        },
        onCloseClick: (_element, _step, { driver: instance }) => {
            shouldPersistPreference = true;
            instance.destroy();
        },
        onDestroyStarted: (_element, _step, { driver: instance }) => {
            shouldPersistPreference = true;
            if (instance.isActive()) {
                instance.destroy();
            }
        },
        onDestroyed: () => {
            detachDialogTrap();
            if (shouldPersistPreference && storageKey) {
                writePreference(storageKey, "completed");
                hideInvite(invite);
            }
            activeDriver = null;
            if (lastReturnFocusEl instanceof HTMLElement && document.contains(lastReturnFocusEl)) {
                lastReturnFocusEl.focus({ preventScroll: true });
            } else {
                const fallback = document.querySelector("[data-tour-start], .fi-user-menu-trigger");
                if (fallback instanceof HTMLElement) {
                    fallback.focus({ preventScroll: true });
                }
            }
        },
    });

    activeDriver.drive();
}

function bindEvents() {
    if (document.documentElement.dataset.talaQuickTourBound === "true") {
        syncInviteVisibility();
        return;
    }
    document.documentElement.dataset.talaQuickTourBound = "true";

    document.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }

        const startBtn = target.closest("[data-tour-start]");
        if (startBtn) {
            event.preventDefault();
            startTour(startBtn);
            return;
        }

        const dismissBtn = target.closest("[data-tour-dismiss]");
        if (dismissBtn) {
            event.preventDefault();
            const invite = getInviteElement();
            writePreference(getStorageKey(invite), "dismissed");
            hideInvite(invite);
            const focusTarget = document.querySelector(".fi-user-menu-trigger, #fi-main-content");
            if (focusTarget instanceof HTMLElement) {
                focusTarget.focus({ preventScroll: true });
            }
        }
    });

    const handleStartEvent = (event) => {
        const customEvent = event instanceof CustomEvent ? event : null;
        startTour(customEvent?.detail?.returnFocusEl ?? null, customEvent?.detail?.role ?? null);
    };

    window.addEventListener("tala:start-quick-tour", handleStartEvent);
    window.addEventListener("tala:start-student-tour", handleStartEvent);

    document.addEventListener("livewire:navigated", () => {
        if (activeDriver) {
            try {
                activeDriver.destroy();
            } catch {
                // Ignore cleanup errors during SPA navigation.
            }
            activeDriver = null;
        }
        syncInviteVisibility();
    });

    syncInviteVisibility();
}

if (typeof document !== "undefined") {
    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", bindEvents, { once: true });
    } else {
        bindEvents();
    }
}
