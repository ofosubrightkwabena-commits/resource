import { useState } from 'react';
import '../components/navbar.css';

const NAV_ITEMS = [
  { id: 'dashboard', label: 'Dashboard',icon: <svg xmlns="http://www.w3.org/2000/svg" width={17} height={17} viewBox="0 0 20 20"><path fill="currentColor" d="M7 17H6a3 3 0 0 1-3-3v-1h4zm10-3a3 3 0 0 1-3 3H8v-4h9zm-5-2H3V6a3 3 0 0 1 3-3h6zm5 0h-4V8h4zm-3-9a3 3 0 0 1 3 3v1h-4V3z"></path></svg> },
  { id: 'browse-halls', label: 'Browse Halls', icon: <svg xmlns="http://www.w3.org/2000/svg" width={17} height={17} viewBox="0 0 24 24"><path fill="currentColor" d="M9 12a3 3 0 1 1 6 0a3 3 0 0 1-6 0"></path><path fill="currentColor" d="M12 3C6.42 3 1.698 6.654.09 11.696L-.009 12l.097.304C1.7 17.346 6.421 21 12 21s10.302-3.654 11.91-8.696l.098-.304l-.097-.304C22.3 6.654 17.578 3 12 3m0 4a5 5 0 1 1 0 10a5 5 0 0 1 0-10"></path></svg> },
  { id: 'my-bookings', label: 'My Bookings', icon: <svg xmlns="http://www.w3.org/2000/svg" width={17} height={17} viewBox="0 0 24 24"><path fill="currentColor" d="M11.99 2C6.47 2 2 6.48 2 12s4.47 10 9.99 10C17.52 22 22 17.52 22 12S17.52 2 11.99 2M12 20c-4.42 0-8-3.58-8-8s3.58-8 8-8s8 3.58 8 8s-3.58 8-8 8m.5-13H11v6l5.25 3.15l.75-1.23l-4.5-2.67z"></path></svg> },
  { id: 'notifications', label: 'Notifications', icon:"🔔" },
  /* { id: 'search', label: 'Search', icon:null }, */
];

function NavBar() {
  const [collapsed, setCollapsed] = useState(false);
  const [activeItem, setActiveItem] = useState('dashboard');

  const handleToggle = () => {
    setCollapsed((previous) => !previous);
  };

  const handleNavClick = (itemId) => {
    setActiveItem(itemId);
  };

  return (
    <aside
      className={collapsed ? 'sidebar sidebar--collapsed' : 'sidebar'}
      aria-label="Primary"
    >
      
      <div className="sidebar__logo-row">
        <div className="sidebar__logo-icon">
          {/* WIUC logo */}
        </div>

        {!collapsed && <span className="sidebar__wordmark">WIUC-RF</span>}

        {!collapsed && (
          <button
            type="button"
            className="sidebar__toggle sidebar__toggle--top"
            onClick={handleToggle}
            aria-label="Collapse sidebar"
          >
            {/* expand svg */}
            <svg xmlns="http://www.w3.org/2000/svg" width={16} height={16} viewBox="0 0 16 16">
	            <path fill="currentColor" fillRule="evenodd" d="M1 8a7 7 0 1 0 14 0A7 7 0 0 0 1 8m5.72 1.97a.75.75 0 1 0 1.06 1.06l2.5-2.5a.75.75 0 0 0 0-1.06l-2.5-2.5a.75.75 0 0 0-1.06 1.06L8.69 8z" clipRule="evenodd"></path>
            </svg>
          </button>
        )}
      </div>

      {collapsed && (
        <button
          type="button"
          className="sidebar__toggle sidebar__toggle--below"
          onClick={handleToggle}
          aria-label="Expand sidebar"
        >
          {/* collapse icon */}
            <svg xmlns="http://www.w3.org/2000/svg" width={16} height={16} viewBox="0 0 16 16">
                <path fill="currentColor" fillRule="evenodd" d="M1 8a7 7 0 1 0 14 0A7 7 0 0 0 1 8m5.72 1.97a.75.75 0 1 0 1.06 1.06l2.5-2.5a.75.75 0 0 0 0-1.06l-2.5-2.5a.75.75 0 0 0-1.06 1.06L8.69 8z" clipRule="evenodd"></path>
            </svg>
        </button>
      )}

      <nav className="sidebar__nav">
        {NAV_ITEMS.map((item) => {
          const isActive = item.id === activeItem;
          return (
            <button
              key={item.id}
              type="button"
              className={
                isActive
                  ? 'sidebar__nav-item sidebar__nav-item--active'
                  : 'sidebar__nav-item'
              }
              onClick={() => handleNavClick(item.id)}
              aria-current={isActive ? 'page' : undefined}
              aria-label={item.label}
            >
                <span className="sidebar__nav-icon" data-icon-slot={item.id}> {item.icon} </span>
                {!collapsed && ( <span className="sidebar__nav-label">{item.label}</span> )}
            </button>
          );
        })}
      </nav>

      <div className="sidebar__bottom">
        <button
          type="button"
          className="sidebar__nav-item"
          aria-label="Account Settings"
        >
          <span className="sidebar__nav-icon" data-icon-slot="account-settings">
            {/* account settings svg */}
            <svg xmlns="http://www.w3.org/2000/svg" width={17} height={17} viewBox="0 0 24 24">
	            <path fill="currentColor" fillRule="evenodd" d="M17 10v1.126c.367.095.714.24 1.032.428l.796-.797l1.415 1.415l-.797.796c.188.318.333.665.428 1.032H21v2h-1.126c-.095.367-.24.714-.428 1.032l.797.796l-1.415 1.415l-.796-.797a4 4 0 0 1-1.032.428V20h-2v-1.126a4 4 0 0 1-1.032-.428l-.796.797l-1.415-1.415l.797-.796A4 4 0 0 1 12.126 16H11v-2h1.126c.095-.367.24-.714.428-1.032l-.797-.796l1.415-1.415l.796.797A4 4 0 0 1 15 11.126V10zm.406 3.578l.016.016c.354.358.574.85.578 1.392v.028a2 2 0 0 1-3.409 1.406l-.01-.012a2 2 0 0 1 2.826-2.83ZM5 8a4 4 0 1 1 7.938.703a7.03 7.03 0 0 0-3.235 3.235A4 4 0 0 1 5 8m4.29 5H7a4 4 0 0 0-4 4v1a2 2 0 0 0 2 2h6.101A6.98 6.98 0 0 1 9 15c0-.695.101-1.366.29-2" clipRule="evenodd"></path>
            </svg>
          </span>
          {!collapsed && (
            <span className="sidebar__nav-label">Account Settings</span>
          )}
        </button>

        <div className="sidebar__profile">
          <div className="sidebar__avatar" aria-hidden="true">
            KO
          </div>
          {!collapsed && (
            <div className="sidebar__profile-info">
              <span className="sidebar__profile-name">Kwabena Ofosu</span>
              <span className="sidebar__profile-role">SCOT</span>
            </div>
          )}
        </div>
      </div>
    </aside>
  );
}

export default NavBar