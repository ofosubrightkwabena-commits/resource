import { sendRequest } from "./apiClient";

// Dashboard API calls. All of them need a signed-in admin; a failed call whose
// error has sessionExpired === true means the admin must sign in again.

// Departments, cohorts (backend/shared/academics.php), rep email domain and password rule.
export async function getOptions() {
  const data = await sendRequest("meta.options");
  return {
    departments: data.departments || [],
    cohorts: data.cohorts || [],
    repMinPasswordLength: data.rep_min_password_length || 8,
    repEmailDomain: data.rep_email_domain || "",
  };
}

export function getOverview() {
  return sendRequest("overview.summary");
}

export async function getProfile() {
  const data = await sendRequest("admin.profile");
  return data.profile;
}

export function updateProfile({ fullName, staffId, currentPassword, newPassword }) {
  return sendRequest("admin.profile.update", {
    full_name: fullName,
    staff_id: staffId,
    current_password: currentPassword,
    new_password: newPassword,
  });
}

export function listReps({ search = "", status = "all", page = 1, pageSize = 10 }) {
  return sendRequest("reps.list", { search, status, page, page_size: pageSize });
}

function repPayload(rep) {
  return {
    full_name: rep.fullName,
    student_id: rep.studentId,
    email: rep.email,
    department_code: rep.departmentCode,
    cohort_code: rep.cohortCode,
    // First password when adding; when editing, "" keeps the current password.
    password: rep.password || "",
  };
}

export function createRep(rep) {
  return sendRequest("reps.create", repPayload(rep));
}

export function updateRep(id, rep) {
  return sendRequest("reps.update", { id, ...repPayload(rep) });
}

export function suspendRep(id, reason) {
  return sendRequest("reps.suspend", { id, reason });
}

export function reinstateRep(id) {
  return sendRequest("reps.reinstate", { id });
}

export function deleteRep(id) {
  return sendRequest("reps.delete", { id });
}

// Today's bookings grouped by hall, plus the numbers for the stat cards.
export function getTimetableToday() {
  return sendRequest("timetable.today");
}

// Releases the hall of an overdue (not activated) booking.
export function revokeBooking(id) {
  return sendRequest("bookings.revoke", { id });
}

// Semesters: name, start and end date, and which one is current.
export function listTerms() {
  return sendRequest("terms.list");
}

function termPayload(term) {
  return { name: term.name, start_date: term.startDate, end_date: term.endDate };
}

export function createTerm(term) {
  return sendRequest("terms.create", termPayload(term));
}

export function updateTerm(id, term) {
  return sendRequest("terms.update", { id, ...termPayload(term) });
}

export function setCurrentTerm(id) {
  return sendRequest("terms.set_current", { id });
}

export function deleteTerm(id) {
  return sendRequest("terms.delete", { id });
}

// One page of past bookings. outcome: all | completed | no_show | revoked | cancelled.
export function getBookingHistory({ from = "", to = "", outcome = "all", search = "", page = 1 }) {
  return sendRequest("bookings.history", { from, to, outcome, search, page });
}
