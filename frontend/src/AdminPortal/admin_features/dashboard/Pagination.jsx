import { Icon } from "./shared";

// 1 2 3 ... 29 style page buttons.
export default function Pagination({ page, pages, onChange }) {
  const numbers = [];
  for (let n = 1; n <= pages; n += 1) {
    if (n === 1 || n === pages || Math.abs(n - page) <= 1) numbers.push(n);
    else if (numbers[numbers.length - 1] !== "...") numbers.push("...");
  }
  return (
    <nav className="ar-pagination" aria-label="Pages">
      <button type="button" className="ar-page-btn" disabled={page <= 1}
        onClick={() => onChange(page - 1)} aria-label="Previous page">
        <Icon name="chevron_left" size={18} />
      </button>
      {numbers.map((n, i) =>
        n === "..." ? (
          <span key={`gap-${i}`} className="ar-page-gap">...</span>
        ) : (
          <button key={n} type="button" className={"ar-page-btn" + (n === page ? " is-active" : "")}
            onClick={() => onChange(n)} aria-current={n === page ? "page" : undefined}>
            {n}
          </button>
        )
      )}
      <button type="button" className="ar-page-btn" disabled={page >= pages}
        onClick={() => onChange(page + 1)} aria-label="Next page">
        <Icon name="chevron_right" size={18} />
      </button>
    </nav>
  );
}

