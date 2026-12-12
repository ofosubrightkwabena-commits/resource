import { useState } from "react";
import '../styles/browsehalls.css';

const DAYS = [
  "Monday",
  "Tuesday",
  "Wednesday",
  "Thursday",
  "Friday",
];

function BuildingIcon() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true">
      <path d="M4 20V5.5L12 2l8 3.5V20M2 20h20M8 8h1m-1 4h1m-1 4h1m6-8h1m-1 4h1m-1 4h1M11 20v-4h2v4" />
    </svg>
  );
}

function CalendarIcon() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true">
      <rect x="3.5" y="5" width="17" height="16" rx="2" />
      <path d="M7.5 3v4M16.5 3v4M3.5 9h17m-12 5 2.2 2.2 4.8-4.8" />
    </svg>
  );
}

function FilterIcon() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true">
      <path d="M4 7h10m4 0h2M4 17h2m4 0h10M14 4v6M8 14v6" />
    </svg>
  );
}

function BrowseHalls() {
  const [selectedDay, setSelectedDay] = useState("Monday");
  const [filterVisible, setFilterVisible] = useState(true);

  return (
    <main className="browse-halls-page">
      <section className="browse-halls-intro" aria-labelledby="browse-halls-title">
        <div className="browse-halls-heading">
          <div className="browse-halls-copy">
            <p className="browse-halls-eyebrow">CAMPUS RESOURCE DIRECTORY</p>
            <h1 id="browse-halls-title">Available Lecture Halls</h1>
            <p className="browse-halls-description">
              Occupancy status, and verified facility reservation
              controls across university blocks. Select any available slot to
              lock in a reservation.
            </p>
          </div>

          <div className="browse-halls-statistics" aria-label="Hall availability summary">
            <article className="browse-halls-stat-card">
              <span className="browse-halls-stat-icon browse-halls-stat-icon-navy">
                <BuildingIcon />
              </span>
              <span className="browse-halls-stat-copy">
                 {/* Repalce this two with actual backend data after writing backend scripts */}
                <span className="browse-halls-stat-label">VERIFIED HALLS</span>
                <strong>28 Verified Units</strong>
              </span>
            </article>

            <article className="browse-halls-stat-card">
              <span className="browse-halls-stat-icon browse-halls-stat-icon-green">
                <CalendarIcon />
              </span>
              <span className="browse-halls-stat-copy">
                {/* Repalce this two with actual backend data after writing backend scripts */}
                <span className="browse-halls-stat-label">OPEN SLOTS TODAY</span>
                <strong className="browse-halls-open-count">14 Open Windows</strong>
              </span>
            </article>
          </div>
        </div>

        <section className="browse-halls-filter-card" aria-label="Schedule filter">
          <div className="browse-halls-filter-top">
            <button
              type="button"
              className="browse-halls-filter-toggle"
              onClick={() => setFilterVisible((visible) => !visible)}
              aria-expanded={filterVisible}
              aria-controls="browse-halls-day-filter"
            >
              <FilterIcon />
              <span>Schedule Filter</span>
              <span className={`browse-halls-chevron ${filterVisible ? "is-open" : ""}`} aria-hidden="true">
                ›
              </span>
            </button>

            <div className="browse-halls-availability-note">
              <span className="browse-halls-live-dot" />
              <span>AVAILABLE SLOTS ONLY (CLICK TO RESERVE)</span>
            </div>
          </div>

          {filterVisible && (
            <div className="browse-halls-day-filter" id="browse-halls-day-filter">
              <span className="browse-halls-day-label">DAY FILTER:</span>
              <div className="browse-halls-day-options" role="group" aria-label="Filter by day">
                {DAYS.map((day) => {
                  const isSelected = selectedDay === day;
                  return (
                    <button
                      key={day}
                      type="button"
                      className={`browse-halls-day-button ${isSelected ? "is-selected" : ""}`}
                      onClick={() => setSelectedDay(day)}
                      aria-pressed={isSelected}
                    >
                      {isSelected && <span className="browse-halls-selected-dot" />}
                      {day}
                      {day === "Monday" && <span className="browse-halls-today-suffix"></span>}
                    </button>
                  );
                })}
              </div>
            </div>
          )}
        </section>
      </section>
    </main>
  );
}

export default BrowseHalls