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

// "Calculate free halls" for the current semester (Overview page).
export function calculateFreeHalls() {
  return sendRequest("freehalls.calculate");
}

// "Import school timetable" (Overview page): read the FET page (its text), then save it.
export function previewSchoolTimetable(html, name) {
  return sendRequest("school.preview", { html, name });
}

export function saveSchoolTimetable(uploadId) {
  return sendRequest("school.save", { upload_id: uploadId });
}

export function deleteTerm(id) {
  return sendRequest("terms.delete", { id });
}

// One page of past bookings. outcome: all | completed | no_show | revoked | cancelled.
export function getBookingHistory({ from = "", to = "", outcome = "all", search = "", page = 1 }) {
  return sendRequest("bookings.history", { from, to, outcome, search, page });
}

// Halls page: blocks, floors, halls, timetable halls not found, clashes. Every change
// returns the whole updated state plus a message.
export function listHalls() {
  return sendRequest("halls.list");
}

function placePayload(place) {
  return { name: place.name, is_restricted: Boolean(place.isRestricted), note: place.note || "" };
}

export function createBlock(block) {
  return sendRequest("blocks.create", placePayload(block));
}

export function updateBlock(id, block) {
  return sendRequest("blocks.update", { id, ...placePayload(block) });
}

export function deleteBlock(id) {
  return sendRequest("blocks.delete", { id });
}

// floorId: one of the block's floors, or null for no floor.
export function createHall(hall) {
  return sendRequest("halls.create", { block_id: hall.blockId, floor_id: hall.floorId ?? null, ...placePayload(hall) });
}

export function updateHall(id, hall) {
  return sendRequest("halls.update", { id, block_id: hall.blockId, floor_id: hall.floorId ?? null, ...placePayload(hall) });
}

export function createFloor(floor) {
  return sendRequest("floors.create", { block_id: floor.blockId, ...placePayload(floor) });
}

export function updateFloor(id, floor) {
  return sendRequest("floors.update", { id, ...placePayload(floor) });
}

export function deleteFloor(id) {
  return sendRequest("floors.delete", { id });
}

export function deleteHall(id) {
  return sendRequest("halls.delete", { id });
}

// A spelling found on timetables (block_key, hall_key) means this hall.
export function linkUnmatchedHall({ blockKey, hallKey, hallId }) {
  return sendRequest("halls.link", { block_key: blockKey, hall_key: hallKey, hall_id: hallId });
}
