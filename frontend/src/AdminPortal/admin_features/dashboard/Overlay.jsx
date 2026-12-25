import { useEffect } from "react";
import { Icon } from "./shared";

// Centered dialog with the navy title bar used by "Add Authorized Course Rep".
// Closes on Escape or a click on the backdrop.
export function Modal({ title, icon, onClose, children, size = "md", tone = "default" }) {
  useEffect(() => {
    const onKey = (event) => event.key === "Escape" && onClose();
    document.addEventListener("keydown", onKey);
    return () => document.removeEventListener("keydown", onKey);
  }, [onClose]);

  return (
    <div className="ar-overlay is-centered" role="presentation">
      <div className="ar-overlay-backdrop" onClick={onClose} />
      <div
        className={`ar-modal is-${size}`}
        role="dialog"
        aria-modal="true"
        aria-label={title}
      >
        <div className="ar-panel-head">
          <div className="ar-panel-head-title">
            <div className={"ar-panel-head-icon" + (tone === "danger" ? " is-danger" : "")}>
              <Icon name={icon} size={20} />
            </div>
            <h2>{title}</h2>
          </div>
          <button type="button" className="ar-panel-close" onClick={onClose} aria-label="Close">
            <Icon name="close" size={20} />
          </button>
        </div>
        {children}
      </div>
    </div>
  );
}

// Yes / no question, e.g. before deleting a rep.
export function ConfirmDialog({ title, icon = "help", message, confirmLabel, busy, error, onConfirm, onClose, danger }) {
  return (
    <Modal title={title} icon={icon} onClose={busy ? () => {} : onClose} size="sm" tone={danger ? "danger" : "default"}>
      <div className="ar-form">
        <p className="ar-dialog-text">{message}</p>
        {error && <p className="ar-form-error" role="alert">{error}</p>}
        <div className="ar-form-actions">
          <button type="button" className="ar-btn is-quiet" onClick={onClose} disabled={busy}>
            Cancel
          </button>
          <button
            type="button"
            className={"ar-btn " + (danger ? "is-danger" : "is-primary")}
            onClick={onConfirm}
            disabled={busy}
          >
            {busy ? "Working..." : confirmLabel}
          </button>
        </div>
      </div>
    </Modal>
  );
}
