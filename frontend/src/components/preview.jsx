import '/src/components/preview.css'

// "image/png" -> "PNG", "application/pdf" -> "PDF"
function shortType(type) {
  if (!type) return "Unknown";
  const sub = type.split("/").pop() || type;
  return sub.replace(/^x-/, "").toUpperCase();
}

// The page's messages ("Accepted File", "Rejected: Large file size") -> status + reason.
function readStatus(message) {
  const text = message || "";
  if (/^rejected/i.test(text)) {
    return { tone: "rejected", label: "Rejected", detail: text.replace(/^rejected:?\s*/i, "") || "This file can't be used." };
  }
  if (/^accepted/i.test(text)) {
    return { tone: "accepted", label: "Accepted", detail: "Ready to submit." };
  }
  return { tone: "neutral", label: "Checked", detail: text };
}

function FileIcon() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true">
      <path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z" />
      <path d="M14 3v5h5M9 13h6M9 17h4" />
    </svg>
  );
}

function StatusIcon({ tone }) {
  return tone === "accepted" ? (
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5" /></svg>
  ) : (
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 7l10 10M17 7 7 17" /></svg>
  );
}

function Preview({name,size,type,imgPrev,message,skeleton,content}) {
  const status = readStatus(message);
  const isImage = typeof type === "string" && type.startsWith("image/");

  return (
    <>

    {skeleton &&(
      <div className="skeleton-card">
      <div className="skeleton skeleton-image"></div>
      <div className="skeleton-content">
        <div className="skeleton skeleton-name">
        </div>
        <div className="skeleton skeleton-size">
        </div>
        <div className="skeleton skeleton-type">
        </div>
        <div className="skeleton skeleton-status"></div>
      </div>
    </div>
    )}
    {/* ------------------------------ */}
    {content && (
      <section className={`fp-card fp-card--${status.tone}`} aria-label="Selected file">
        <div className="fp-thumb">
          {isImage && imgPrev ? (
            <img src={imgPrev} alt={`Preview of ${name || "the selected file"}`} />
          ) : (
            <span className="fp-thumb-icon"><FileIcon /></span>
          )}
        </div>

        <div className="fp-body">
          <p className="fp-name" title={name}>{name || "Unnamed file"}</p>

          <dl className="fp-meta">
            <div>
              <dt>Size</dt>
              <dd>{size}</dd>
            </div>
            <div>
              <dt>Type</dt>
              <dd>{shortType(type)}</dd>
            </div>
          </dl>

          <p className="fp-status" role="status">
            <span className="fp-pill">
              {status.tone !== "neutral" && <StatusIcon tone={status.tone} />}
              {status.label}
            </span>
            {status.detail && <span className="fp-detail">{status.detail}</span>}
          </p>
        </div>
      </section>
    )}
    </>
  )
}
export default Preview
