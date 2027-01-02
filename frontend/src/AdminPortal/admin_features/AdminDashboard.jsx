import { useCallback, useEffect, useState } from "react";
import { logoutAdmin } from "../services/adminAuth";
import { getOptions } from "../services/portalApi";
import { Icon, initials } from "./dashboard/shared";
import OverviewPage from "./dashboard/OverviewPage";
import UserManagementPage from "./dashboard/UserManagementPage";
import TimetablePage from "./dashboard/TimetablePage";
import HistoryPage from "./dashboard/HistoryPage";
import SemestersPage from "./dashboard/SemestersPage";
import HallsPage from "./dashboard/HallsPage";
import ProfileDrawer from "./dashboard/ProfileDrawer";
import "../admin_styles/AdminDashboard.css";

// Pages in the sidebar. Each id is also the URL hash (#users), so a reload
// keeps the admin on the same page. Add new pages here.
const PAGES = [
  { id: "overview", label: "Overview", icon: "dashboard" },
  { id: "timetable", label: "Timetable", icon: "calendar_month" },
  { id: "history", label: "Booking History", icon: "history" },
  { id: "users", label: "User Management", icon: "group" },
  { id: "halls", label: "Halls", icon: "meeting_room" },
  { id: "semesters", label: "Semesters", icon: "date_range" },
];

const INSTITUTION = "Wisconsin International University College";
const COLLAPSE_KEY = "ar-admin-sidebar-collapsed";

function pageFromHash() {
  const id = window.location.hash.replace("#", "");
  return PAGES.some((page) => page.id === id) ? id : "overview";
}

// admin: { email, full_name } of the signed-in admin.
// onSignedOut(message?): called after sign out, or when the session has ended.
function AdminDashboard({ admin, onSignedOut }) {
  const [activeId, setActiveId] = useState(pageFromHash);
  const [collapsed, setCollapsed] = useState(
    () => window.localStorage.getItem(COLLAPSE_KEY) === "1"
  );
  const [profileOpen, setProfileOpen] = useState(false);
  const [currentAdmin, setCurrentAdmin] = useState(admin);
  const [options, setOptions] = useState(null);
  const [optionsError, setOptionsError] = useState("");

  // Any API error goes through here: an ended session returns to sign in.
  // Returns true when it handled the error.
  const handleApiError = useCallback(
    (error) => {
      if (error?.sessionExpired) {
        onSignedOut(error.message);
        return true;
      }
      return false;
    },
    [onSignedOut]
  );

  useEffect(() => {
    const onHashChange = () => setActiveId(pageFromHash());
    window.addEventListener("hashchange", onHashChange);
    return () => window.removeEventListener("hashchange", onHashChange);
  }, []);

  // Departments and cohorts come from the backend config, loaded once.
  useEffect(() => {
    getOptions()
      .then(setOptions)
      .catch((error) => {
        if (!handleApiError(error)) setOptionsError(error.message);
      });
  }, [handleApiError]);

  function toggleSidebar() {
    setCollapsed((value) => {
      window.localStorage.setItem(COLLAPSE_KEY, value ? "0" : "1");
      return !value;
    });
  }

  async function handleSignOut() {
    try {
      await logoutAdmin();
    } catch {
      // The server session expires on its own if this request fails.
    }
    window.location.hash = "";
    onSignedOut();
  }

  const displayName = currentAdmin?.full_name || currentAdmin?.email || "Administrator";

  return (
    <div className={"ar-dash" + (collapsed ? " is-collapsed" : "")}>
      <aside className="ar-dash-sidebar">
        <div>
          <div className="ar-dash-logo-row">
            <div className="ar-dash-logo">
              <div className="ar-dash-logo-box">
                <Icon name="account_balance" size={20} />
              </div>
              <div className="ar-dash-logo-text">
                <span className="ar-dash-wordmark">WIUC-RF</span>
                <span className="ar-dash-badge">Admin Registry</span>
              </div>
            </div>
            <button
              type="button"
              className="ar-dash-collapse"
              onClick={toggleSidebar}
              aria-label={collapsed ? "Expand sidebar" : "Collapse sidebar"}
              title={collapsed ? "Expand sidebar" : "Collapse sidebar"}
            >
              <Icon name="chevron_left" size={18} />
            </button>
          </div>

          <nav className="ar-dash-nav" aria-label="Admin pages">
            {PAGES.map((page) => (
              <a
                key={page.id}
                href={`#${page.id}`}
                className={"ar-dash-nav-item" + (page.id === activeId ? " is-active" : "")}
                aria-current={page.id === activeId ? "page" : undefined}
                title={collapsed ? page.label : undefined}
              >
                <Icon name={page.icon} size={17} />
                <span className="ar-dash-nav-label">{page.label}</span>
              </a>
            ))}
          </nav>
        </div>

        <div className="ar-dash-account">
          <div className="ar-dash-account-who">
            <div className="ar-dash-avatar">{initials(currentAdmin?.full_name, currentAdmin?.email)}</div>
            <div className="ar-dash-account-text">
              <span className="ar-dash-account-name">{displayName}</span>
              <span className="ar-dash-account-role">Admin</span>
            </div>
          </div>
          <button
            type="button"
            className="ar-dash-logout"
            onClick={handleSignOut}
            title="Sign out"
            aria-label="Sign out"
          >
            <Icon name="logout" size={16} />
          </button>
        </div>
      </aside>

      <div className="ar-dash-body">
        <header className="ar-dash-header">
          <div className="ar-dash-institution">
            <Icon name="domain" size={16} />
            <span>{INSTITUTION}</span>
          </div>
          <button
            type="button"
            className="ar-dash-profile-button"
            onClick={() => setProfileOpen(true)}
            title="Admin profile"
            aria-label="Open admin profile"
          >
            <Icon name="person" size={18} />
          </button>
        </header>

        <main className="ar-dash-main">
          {optionsError && <p className="ar-dash-banner is-error">{optionsError}</p>}

          {activeId === "overview" && (
            <OverviewPage onApiError={handleApiError} onOpenProfile={() => setProfileOpen(true)} />
          )}
          {activeId === "timetable" && (
            <TimetablePage options={options} onApiError={handleApiError} />
          )}
          {activeId === "history" && (
            <HistoryPage options={options} onApiError={handleApiError} />
          )}
          {activeId === "users" && (
            <UserManagementPage options={options} onApiError={handleApiError} />
          )}
          {activeId === "halls" && <HallsPage onApiError={handleApiError} />}
          {activeId === "semesters" && <SemestersPage onApiError={handleApiError} />}
        </main>
      </div>

      <ProfileDrawer
        open={profileOpen}
        onClose={() => setProfileOpen(false)}
        onApiError={handleApiError}
        onSaved={(profile) =>
          setCurrentAdmin((value) => ({ ...value, full_name: profile.full_name }))
        }
      />
    </div>
  );
}

export default AdminDashboard;
