import { useCallback, useEffect, useState } from "react";
import { getBookingHistory } from "../../services/portalApi";
import { Icon, errorText, optionLabel } from "./shared";
import Pagination from "./Pagination";

const OUTCOMES = [
  { id: "all", label: "All" },
  { id: "completed", label: "Completed" },
  { id: "no_show", label: "No-show" },
  { id: "revoked", label: "Revoked" },
  { id: "cancelled", label: "Cancelled" },
];

const OUTCOME_LABELS = {
  completed: "Completed",
  no_show: "No-show",
  revoked: "Revoked",
  cancelled: "Cancelled",
};

// Past bookings (before today), loaded one page at a time from the server.
// Records older than the retention period are removed by the backend.
function HistoryPage({ options, onApiError }) {
  const [search, setSearch] = useState("");
  const [query, setQuery] = useState("");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [outcome, setOutcome] = useState("all");
  const [page, setPage] = useState(1);
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    const timer = setTimeout(() => {
      setQuery(search.trim());
      setPage(1);
    }, 300);
    return () => clearTimeout(timer);
  }, [search]);

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const result = await getBookingHistory({ from, to, outcome, search: query, page });
      setData(result);
      if (result.page !== page) setPage(result.page);
    } catch (err) {
      if (!onApiError(err)) setError(errorText(err));
    } finally {
      setLoading(false);
    }
  }, [from, to, outcome, query, page, onApiError]);

  useEffect(() => {
    load();
  }, [load]);

  const bookings = data?.bookings || [];
  const range = data?.range;
  const first = data && data.total ? (data.page - 1) * data.page_size + 1 : 0;
  const last = data ? Math.min(data.page * data.page_size, data.total) : 0;

  return (
    <div className="ar-page">
      <section className="ar-card ar-page-head">
        <div className="ar-page-head-text">
          <h1>Booking History</h1>
          <p>
            Past hall bookings from the last {data?.retention_months ?? 5} months. Older
            records are removed automatically.
          </p>
        </div>
        <span className="ar-page-head-seal" aria-hidden="true">
          <Icon name="history" size={160} />
        </span>
      </section>

      <section className="ar-card ar-filters">
        <div className="ar-search">
          <Icon name="search" size={18} className="ar-search-icon" />
          <input type="search" value={search} onChange={(e) => setSearch(e.target.value)}
            placeholder="Filter by hall, course, or rep..." aria-label="Search bookings" />
        </div>
        <div className="ar-date-range">
          <label>
            <span>From</span>
            <input type="date" value={from} min={range?.oldest} max={to || range?.latest}
              onChange={(e) => { setFrom(e.target.value); setPage(1); }} />
          </label>
          <label>
            <span>To</span>
            <input type="date" value={to} min={from || range?.oldest} max={range?.latest}
              onChange={(e) => { setTo(e.target.value); setPage(1); }} />
          </label>
          {(from || to) && (
            <button type="button" className="ar-btn is-quiet is-small"
              onClick={() => { setFrom(""); setTo(""); setPage(1); }}>
              Clear dates
            </button>
          )}
        </div>
        <div className="ar-tabs" role="tablist" aria-label="Filter by outcome">
          {OUTCOMES.map((o) => (
            <button key={o.id} type="button" role="tab" aria-selected={outcome === o.id}
              className={`ar-tab is-tab-${o.id}` + (outcome === o.id ? " is-selected" : "")}
              onClick={() => { setOutcome(o.id); setPage(1); }}>
              {o.label}
            </button>
          ))}
        </div>
      </section>

      {error && <p className="ar-dash-banner is-error" role="alert">{error}</p>}

      <section className="ar-card ar-table-card">
        <div className="ar-table-scroll">
          <table className="ar-table">
            <thead>
              <tr>
                <th>Date &amp; Time</th>
                <th>Hall</th>
                <th>Course &amp; Rep</th>
                <th>Outcome</th>
                <th>Details</th>
              </tr>
            </thead>
            <tbody>
              {bookings.map((b) => (
                <tr key={b.id}>
                  <td>
                    <div className="ar-rep-id">
                      <span className="ar-mono ar-strong">{formatDay(b.date)}</span>
                      <span className="ar-rep-dept">{b.start}–{b.end}</span>
                    </div>
                  </td>
                  <td>
                    <div className="ar-rep-id">
                      <span className="ar-history-main">{b.hall.name}</span>
                      <span className="ar-mono ar-muted">{b.hall.block}</span>
                    </div>
                  </td>
                  <td>
                    <div className="ar-rep-id">
                      <span className="ar-history-main">{b.course_code}: {b.course_title}</span>
                      <span className="ar-rep-dept">
                        {b.rep.name}
                        {options && ` · ${optionLabel(options.cohorts, b.rep.cohort_code, "short")}`}
                      </span>
                    </div>
                  </td>
                  <td>
                    <span className={`ar-chip is-${b.display_status}`}>
                      {OUTCOME_LABELS[b.display_status] || b.display_status}
                    </span>
                  </td>
                  <td className="ar-history-details">{details(b)}</td>
                </tr>
              ))}
              {!loading && bookings.length === 0 && (
                <tr><td colSpan={5} className="ar-table-empty">No past bookings match these filters.</td></tr>
              )}
              {loading && bookings.length === 0 && (
                <tr><td colSpan={5} className="ar-table-empty">Loading booking history...</td></tr>
              )}
            </tbody>
          </table>
        </div>
        <div className="ar-table-footer">
          <span>
            {data && data.total
              ? `Displaying ${first}–${last} of ${data.total} bookings`
              : "No bookings to display"}
          </span>
          {data && data.pages > 1 && (
            <Pagination page={data.page} pages={data.pages} onChange={setPage} />
          )}
        </div>
      </section>
    </div>
  );
}

function details(b) {
  if (b.display_status === "completed" && b.activated_at) return `Activated at ${b.activated_at.slice(11)}`;
  if (b.display_status === "revoked") {
    const when = b.revoked_at ? b.revoked_at.slice(11) : "";
    return `Revoked${when ? ` at ${when}` : ""}${b.revoked_by ? ` by ${b.revoked_by}` : ""}`;
  }
  if (b.display_status === "no_show") return "Not activated; hall stayed empty";
  if (b.display_status === "cancelled") return "Cancelled by the rep";
  return "—";
}

function formatDay(value) {
  const date = new Date(`${value}T00:00:00`);
  return date.toLocaleDateString(undefined, { weekday: "short", day: "numeric", month: "short", year: "numeric" });
}

export default HistoryPage;
