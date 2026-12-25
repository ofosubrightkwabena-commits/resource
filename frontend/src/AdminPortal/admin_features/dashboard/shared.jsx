// Small pieces shared by the dashboard screens.

// A Material Symbols icon, e.g. <Icon name="group" size={17} />.
export function Icon({ name, size = 18, className = "" }) {
  return (
    <span
      className={"material-symbols-outlined ar-icon " + className}
      style={{ fontSize: size }}
      aria-hidden="true"
    >
      {name}
    </span>
  );
}

// "Kwame Mensah" -> "KM"; falls back to the email's first letters.
export function initials(name, email = "") {
  const source = (name || "").replace(/^(dr|mr|mrs|ms|prof)\.?\s+/i, "").trim();
  const words = source.split(/\s+/).filter(Boolean);
  if (words.length >= 2) return (words[0][0] + words[words.length - 1][0]).toUpperCase();
  if (words.length === 1) return words[0].slice(0, 2).toUpperCase();
  return (email || "?").slice(0, 2).toUpperCase();
}

// Database times are UTC ("2026-12-12 16:48:36"); show them in local time.
export function formatDateTime(value) {
  if (!value) return "—";
  const date = new Date(value.replace(" ", "T") + "Z");
  if (Number.isNaN(date.getTime())) return value;
  return date.toLocaleString(undefined, {
    day: "numeric",
    month: "short",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit",
  });
}

export function errorText(error) {
  return error instanceof Error && error.message
    ? error.message
    : "The request could not be completed. Please try again.";
}

// Looks up a department or cohort by code. Codes removed from the backend
// config still display, marked "(not listed)".
export function optionLabel(list, code, field = "name") {
  const item = list.find((entry) => entry.code === code);
  return item ? item[field] : `${code} (not listed)`;
}
