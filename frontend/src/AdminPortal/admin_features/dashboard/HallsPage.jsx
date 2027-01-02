import { useCallback, useEffect, useMemo, useState } from "react";
import {
  listHalls, createBlock, updateBlock, deleteBlock,
  createFloor, updateFloor, deleteFloor,
  createHall, updateHall, deleteHall, linkUnmatchedHall,
} from "../../services/portalApi";
import { Icon, errorText } from "./shared";
import { Modal, ConfirmDialog } from "./Overlay";
import { Field } from "./ProfileDrawer";

const NEW = "new";

// The same rules as backend/shared/halls.php: names are compared without capitals,
// spaces or punctuation, and "Block D" and "D" are the same block.
function placeKey(name) {
  return (name || "").replace(/[^A-Z0-9]/gi, "").toUpperCase();
}

function blockKey(name) {
  return placeKey(name).replace(/^BLOCK(?=.)/, "");
}

// The floor a hall's name starts with: "2nd floor hall A" -> "2ND FLOOR". "" when it doesn't say.
function floorFromHallName(name) {
  const m = /^\s*((?:GROUND|FIRST|SECOND|THIRD|FOURTH|FIFTH|\d+\s*(?:ST|ND|RD|TH)?)\s+FLOOR)\b/i.exec(name || "");
  return m ? m[1].replace(/\s+/g, " ").toUpperCase() : "";
}

function IconButton({ icon, label, tone = "", onClick }) {
  return (
    <button type="button" className={`ar-icon-button ${tone ? "is-" + tone : ""}`}
      title={label} aria-label={label} onClick={onClick}>
      <Icon name={icon} size={18} />
    </button>
  );
}

function RestrictedSwitch({ id, checked, onChange, help }) {
  return (
    <label className="ar-check" htmlFor={id}>
      <input id={id} type="checkbox" checked={checked} onChange={(e) => onChange(e.target.checked)} />
      <span className="ar-check-text">
        <strong>Restricted</strong>
        <span>{help}</span>
      </span>
    </label>
  );
}

const PLACE_KINDS = {
  block: {
    noun: "Block", icon: "domain", example: "BLOCK D", notePlaceholder: "e.g. Laboratories, staff only",
    help: "None of this block's halls are listed as free or can be booked.",
    create: (values) => createBlock(values),
    update: (id, values) => updateBlock(id, values),
  },
  floor: {
    noun: "Floor", icon: "layers", example: "2ND FLOOR", notePlaceholder: "e.g. Staff offices",
    help: "None of the halls on this floor are listed as free or can be booked, even if the block is open.",
    create: (values) => createFloor(values),
    update: (id, values) => updateFloor(id, values),
  },
};

// Add / edit a block or a floor: name, Restricted switch, note.
function PlaceForm({ kind, place, blockId, blockName, onClose, onSaved, onApiError }) {
  const k = PLACE_KINDS[kind];
  const editing = Boolean(place);
  const [name, setName] = useState(place?.name || "");
  const [restricted, setRestricted] = useState(place?.is_restricted || false);
  const [note, setNote] = useState(place?.note || "");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");

  async function handleSubmit(event) {
    event.preventDefault();
    setError("");
    if (!name.trim()) return setError(`Enter the ${k.noun.toLowerCase()}'s name, e.g. ${k.example}.`);
    setSaving(true);
    try {
      const values = { blockId, name: name.trim(), isRestricted: restricted, note: note.trim() };
      onSaved(editing ? await k.update(place.id, values) : await k.create(values));
    } catch (err) {
      if (!onApiError(err)) setError(errorText(err));
      setSaving(false);
    }
  }

  const title = `${editing ? "Edit" : "Add"} ${k.noun}${kind === "floor" && blockName ? ` · ${blockName}` : ""}`;
  return (
    <Modal title={title} icon={k.icon} onClose={saving ? () => {} : onClose}>
      <form className="ar-form" onSubmit={handleSubmit} noValidate>
        <Field label={`${k.noun} Name`} icon={k.icon} htmlFor={`${kind}-name`}>
          <input id={`${kind}-name`} type="text" value={name} maxLength={100} autoFocus
            placeholder={`e.g. ${k.example}`} onChange={(e) => setName(e.target.value)} />
        </Field>
        <RestrictedSwitch id={`${kind}-restricted`} checked={restricted} onChange={setRestricted} help={k.help} />
        <Field label="Note (optional)" icon="sticky_note_2" htmlFor={`${kind}-note`}>
          <input id={`${kind}-note`} type="text" value={note} maxLength={255}
            placeholder={k.notePlaceholder} onChange={(e) => setNote(e.target.value)} />
        </Field>
        {error && <p className="ar-form-error" role="alert">{error}</p>}
        <div className="ar-form-actions">
          <button type="button" className="ar-btn is-quiet" onClick={onClose} disabled={saving}>Cancel</button>
          <button type="submit" className="ar-btn is-primary" disabled={saving}>
            {saving ? "Saving..." : editing ? "Save Changes" : `Add ${k.noun}`}
          </button>
        </div>
      </form>
    </Modal>
  );
}

// Add / edit a hall. "New block…" / "New floor…" create them first (e.g. when adding
// a hall that a timetable named in a block that isn't listed yet). The floor follows
// the hall's name ("2ND FLOOR HALL A" -> 2ND FLOOR) until the admin picks one.
function HallForm({ hall, blocks, preset, onClose, onSaved, onApiError }) {
  const editing = Boolean(hall);
  const presetBlock = preset?.blockName ? blocks.find((b) => blockKey(b.name) === blockKey(preset.blockName)) : null;
  const [blockId, setBlockId] = useState(
    String(hall?.block_id ?? preset?.blockId ?? presetBlock?.id ?? (preset?.blockName ? NEW : blocks[0]?.id ?? NEW))
  );
  const [newBlockName, setNewBlockName] = useState(presetBlock ? "" : preset?.blockName || "");
  const [name, setName] = useState(hall?.name || preset?.hallName || "");
  // null = follow the hall's name; "" = no floor; an id; or NEW
  const [floorChoice, setFloorChoice] = useState(editing ? String(hall.floor_id ?? "") : null);
  const [newFloorName, setNewFloorName] = useState("");
  const [restricted, setRestricted] = useState(hall?.is_restricted || false);
  const [note, setNote] = useState(hall?.note || "");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");

  const floors = blocks.find((b) => String(b.id) === blockId)?.floors || [];
  const nameFloor = floorFromHallName(name);
  const suggested = nameFloor ? floors.find((f) => placeKey(f.name) === placeKey(nameFloor)) : null;
  const floorValue = floorChoice ?? (suggested ? String(suggested.id) : "");
  const offerNewFloor = nameFloor && !suggested && floorValue === "";

  function chooseBlock(value) {
    setBlockId(value);
    setFloorChoice(null); // floors belong to a block
  }

  async function handleSubmit(event) {
    event.preventDefault();
    setError("");
    if (blockId === NEW && !newBlockName.trim()) return setError("Enter the new block's name, e.g. BLOCK D.");
    if (floorValue === NEW && !newFloorName.trim()) return setError("Enter the new floor's name, e.g. 2ND FLOOR.");
    if (!name.trim()) return setError("Enter the hall's name, e.g. 2ND FLOOR HALL A.");
    setSaving(true);
    try {
      let targetBlock = Number(blockId);
      if (blockId === NEW) {
        const created = await createBlock({ name: newBlockName.trim(), isRestricted: false, note: "" });
        targetBlock = created.blocks.find((b) => blockKey(b.name) === blockKey(newBlockName))?.id;
        setBlockId(String(targetBlock)); // if a later step fails, don't create the block twice
      }
      let targetFloor = floorValue === "" ? null : Number(floorValue);
      if (floorValue === NEW) {
        const created = await createFloor({ blockId: targetBlock, name: newFloorName.trim(), isRestricted: false, note: "" });
        targetFloor = created.blocks.find((b) => b.id === targetBlock)?.floors
          .find((f) => placeKey(f.name) === placeKey(newFloorName))?.id ?? null;
        setFloorChoice(String(targetFloor));
      }
      const values = { blockId: targetBlock, floorId: targetFloor, name: name.trim(), isRestricted: restricted, note: note.trim() };
      onSaved(editing ? await updateHall(hall.id, values) : await createHall(values));
    } catch (err) {
      if (!onApiError(err)) setError(errorText(err));
      setSaving(false);
    }
  }

  return (
    <Modal title={editing ? "Edit Hall" : "Add Hall"} icon="meeting_room" onClose={saving ? () => {} : onClose}>
      <form className="ar-form" onSubmit={handleSubmit} noValidate>
        <div className="ar-form-grid">
          <div className="ar-field">
            <label htmlFor="hall-block">Block</label>
            <select id="hall-block" className="ar-select" value={blockId} onChange={(e) => chooseBlock(e.target.value)}>
              {blocks.map((b) => (
                <option key={b.id} value={b.id}>{b.name}{b.is_restricted ? " (restricted)" : ""}</option>
              ))}
              <option value={NEW}>New block…</option>
            </select>
          </div>
          <div className="ar-field">
            <label htmlFor="hall-floor">Floor</label>
            <select id="hall-floor" className="ar-select" value={floorValue} onChange={(e) => setFloorChoice(e.target.value)}>
              <option value="">No floor</option>
              {floors.map((f) => (
                <option key={f.id} value={f.id}>{f.name}{f.is_restricted ? " (restricted)" : ""}</option>
              ))}
              <option value={NEW}>New floor…</option>
            </select>
          </div>
        </div>
        {blockId === NEW && (
          <Field label="New Block Name" icon="add_business" htmlFor="hall-new-block">
            <input id="hall-new-block" type="text" value={newBlockName} maxLength={100}
              placeholder="e.g. BLOCK D" onChange={(e) => setNewBlockName(e.target.value)} />
          </Field>
        )}
        {floorValue === NEW && (
          <Field label="New Floor Name" icon="layers" htmlFor="hall-new-floor">
            <input id="hall-new-floor" type="text" value={newFloorName} maxLength={100}
              placeholder="e.g. 2ND FLOOR" onChange={(e) => setNewFloorName(e.target.value)} />
          </Field>
        )}
        <Field label="Hall Name" icon="meeting_room" htmlFor="hall-name">
          <input id="hall-name" type="text" value={name} maxLength={100} autoFocus
            placeholder="e.g. 2ND FLOOR HALL A" onChange={(e) => setName(e.target.value)} />
        </Field>
        {offerNewFloor && (
          <p className="ar-form-hint">
            The name suggests <strong>{nameFloor}</strong>, which isn't a floor of this block yet.{" "}
            <button type="button" className="ar-link-button"
              onClick={() => { setFloorChoice(NEW); setNewFloorName(nameFloor); }}>
              Add {nameFloor}
            </button>
          </p>
        )}
        <RestrictedSwitch id="hall-restricted" checked={restricted} onChange={setRestricted}
          help="This hall is never listed as free or bookable, even if its block and floor are open." />
        <Field label="Note (optional)" icon="sticky_note_2" htmlFor="hall-note">
          <input id="hall-note" type="text" value={note} maxLength={255}
            placeholder="e.g. Board room, management only" onChange={(e) => setNote(e.target.value)} />
        </Field>
        <p className="ar-form-hint">
          Use the hall's name exactly as it appears on the timetables (capitals, spaces and punctuation don't matter),
          so timetable lectures in this hall are linked to it automatically.
        </p>
        {error && <p className="ar-form-error" role="alert">{error}</p>}
        <div className="ar-form-actions">
          <button type="button" className="ar-btn is-quiet" onClick={onClose} disabled={saving}>Cancel</button>
          <button type="submit" className="ar-btn is-primary" disabled={saving}>
            {saving ? "Saving..." : editing ? "Save Changes" : "Add Hall"}
          </button>
        </div>
      </form>
    </Modal>
  );
}

// "Link to a hall": the timetable's spelling means one of the listed halls.
function LinkForm({ item, blocks, onClose, onSaved, onApiError }) {
  const halls = blocks.flatMap((b) => b.halls.map((h) => ({ ...h, block: b.name })));
  const [hallId, setHallId] = useState(String(halls[0]?.id ?? ""));
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");

  async function handleSubmit(event) {
    event.preventDefault();
    if (!hallId) return setError("Add the hall first, then link to it.");
    setSaving(true);
    try {
      onSaved(await linkUnmatchedHall({ blockKey: item.block_key, hallKey: item.hall_key, hallId: Number(hallId) }));
    } catch (err) {
      if (!onApiError(err)) setError(errorText(err));
      setSaving(false);
    }
  }

  return (
    <Modal title="Link to a Hall" icon="link" onClose={saving ? () => {} : onClose}>
      <form className="ar-form" onSubmit={handleSubmit} noValidate>
        <p className="ar-dialog-text">
          Timetables name <strong>{item.hall}</strong>{item.block ? <> in <strong>{item.block}</strong></> : null}.
          Which of your halls is it? Later timetables with the same spelling are linked too.
        </p>
        <div className="ar-field">
          <label htmlFor="link-hall">Hall</label>
          <select id="link-hall" className="ar-select" value={hallId} onChange={(e) => setHallId(e.target.value)}>
            {halls.map((h) => (
              <option key={h.id} value={h.id}>{h.block} · {h.name}</option>
            ))}
          </select>
        </div>
        {error && <p className="ar-form-error" role="alert">{error}</p>}
        <div className="ar-form-actions">
          <button type="button" className="ar-btn is-quiet" onClick={onClose} disabled={saving}>Cancel</button>
          <button type="submit" className="ar-btn is-primary" disabled={saving || halls.length === 0}>
            {saving ? "Linking..." : "Link"}
          </button>
        </div>
      </form>
    </Modal>
  );
}

function floorOf(hall, block) {
  return block.floors.find((f) => f.id === hall.floor_id) || null;
}

function hallState(hall, block) {
  if (hall.is_restricted) return { label: "Restricted", tone: "suspended" };
  if (block.is_restricted) return { label: "Hidden (block restricted)", tone: "ended" };
  if (floorOf(hall, block)?.is_restricted) return { label: "Hidden (floor restricted)", tone: "ended" };
  return { label: "Open", tone: "active" };
}

function lectures(n) {
  return `${n} ${n === 1 ? "lecture" : "lectures"}`;
}

// Minimal hall management: blocks, their (optional) floors and their halls, each of
// which can be restricted. Restricted ones are left out of the free-hall calculation.
function HallsPage({ onApiError }) {
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const [notice, setNotice] = useState("");
  const [placeForm, setPlaceForm] = useState(null);      // { kind: "block"|"floor", place?, block? }
  const [hallForm, setHallForm] = useState(null);        // { hall?, preset? }
  const [linkItem, setLinkItem] = useState(null);
  const [deleteTarget, setDeleteTarget] = useState(null); // { kind, item }
  const [busy, setBusy] = useState(false);
  const [actionError, setActionError] = useState("");

  const load = useCallback(() => {
    listHalls().then(
      (result) => {
        setData(result);
        setLoadError("");
        setLoading(false);
      },
      (error) => {
        if (!onApiError(error)) setLoadError(errorText(error));
        setLoading(false);
      }
    );
  }, [onApiError]);

  useEffect(() => {
    load();
  }, [load]);

  useEffect(() => {
    if (!notice) return undefined;
    const timer = setTimeout(() => setNotice(""), 7000);
    return () => clearTimeout(timer);
  }, [notice]);

  // Every change returns the whole new state.
  function saved(result) {
    setData(result);
    setNotice(result.message);
    setPlaceForm(null);
    setHallForm(null);
    setLinkItem(null);
    setDeleteTarget(null);
    setActionError("");
  }

  async function runAction(action) {
    setBusy(true);
    setActionError("");
    try {
      saved(await action());
    } catch (error) {
      if (!onApiError(error)) setActionError(errorText(error));
    } finally {
      setBusy(false);
    }
  }

  // Quick Restricted switch on a hall or floor row (keeps everything else as it is).
  async function toggle(action) {
    try {
      saved(await action());
    } catch (error) {
      if (!onApiError(error)) setLoadError(errorText(error));
    }
  }

  const toggleHall = (hall) => toggle(() => updateHall(hall.id, {
    blockId: hall.block_id, floorId: hall.floor_id, name: hall.name, isRestricted: !hall.is_restricted, note: hall.note || "",
  }));

  const toggleFloor = (floor) => toggle(() => updateFloor(floor.id, {
    name: floor.name, isRestricted: !floor.is_restricted, note: floor.note || "",
  }));

  const blocks = useMemo(() => data?.blocks || [], [data]);
  const unmatched = data?.unmatched || [];
  const clashes = data?.clashes || [];
  const counts = useMemo(() => {
    const halls = blocks.flatMap((b) => b.halls.map((h) => ({ h, b })));
    return {
      halls: halls.length,
      open: halls.filter(({ h, b }) => !h.is_restricted && !b.is_restricted && !floorOf(h, b)?.is_restricted).length,
    };
  }, [blocks]);

  return (
    <div className="ar-page">
      <section className="ar-card ar-page-head">
        <div className="ar-page-head-text">
          <h1>Halls</h1>
          <p>
            Name the school's blocks, their floors (optional) and lecture halls. Restricted blocks, floors and
            halls are never listed as free, so reps can't book them.
          </p>
        </div>
        <div className="ar-hall-head-actions">
          <button type="button" className="ar-btn is-quiet is-large" onClick={() => setPlaceForm({ kind: "block" })}>
            <Icon name="domain_add" size={19} />
            <span>Add Block</span>
          </button>
          <button type="button" className="ar-btn is-primary is-large" onClick={() => setHallForm({})}>
            <Icon name="add" size={19} />
            <span>Add Hall</span>
          </button>
        </div>
        <span className="ar-page-head-seal" aria-hidden="true">
          <Icon name="meeting_room" size={160} />
        </span>
      </section>

      <section className="ar-card ar-term-current" aria-label="Summary">
        <Icon name="apartment" size={20} />
        {loading ? (
          <span>Loading…</span>
        ) : (
          <span>
            <strong>{blocks.length}</strong> {blocks.length === 1 ? "block" : "blocks"} ·{" "}
            <strong>{counts.halls}</strong> {counts.halls === 1 ? "hall" : "halls"} ·{" "}
            <strong>{counts.open}</strong> open for booking
          </span>
        )}
      </section>

      {notice && <p className="ar-dash-banner is-success" role="status">{notice}</p>}
      {loadError && <p className="ar-dash-banner is-error" role="alert">{loadError}</p>}

      {unmatched.length > 0 && (
        <section className="ar-card ar-hall-alert" aria-labelledby="unmatched-title">
          <header className="ar-hall-alert-head">
            <Icon name="help" size={20} />
            <div>
              <h2 id="unmatched-title">Halls not found ({unmatched.length})</h2>
              <p>
                Submitted timetables name these halls, but they aren't in your list, so their lectures don't make
                any hall busy. Add each hall, or link it to one of yours if it's spelled differently.
              </p>
            </div>
          </header>
          <ul className="ar-hall-alert-list">
            {unmatched.map((item) => (
              <li key={`${item.block_key}|${item.hall_key}`}>
                <div>
                  <p className="ar-hall-alert-name">
                    {item.block ? <span className="ar-mono">{item.block} · </span> : null}{item.hall}
                  </p>
                  <p className="ar-hall-alert-meta">
                    {lectures(item.lectures)} · {item.classes.map((c) => `${c.rep}${c.class ? ` (${c.class})` : ""}`).join(", ")}
                  </p>
                </div>
                <div className="ar-row-actions">
                  <button type="button" className="ar-btn is-quiet"
                    onClick={() => setHallForm({ preset: { blockName: item.block || "", hallName: item.hall } })}>
                    <Icon name="add" size={17} /><span>Add hall</span>
                  </button>
                  {counts.halls > 0 && (
                    <button type="button" className="ar-btn is-quiet" onClick={() => setLinkItem(item)}>
                      <Icon name="link" size={17} /><span>Link</span>
                    </button>
                  )}
                </div>
              </li>
            ))}
          </ul>
        </section>
      )}

      {clashes.length > 0 && (
        <section className="ar-card ar-hall-alert is-clash" aria-labelledby="clash-title">
          <header className="ar-hall-alert-head">
            <Icon name="warning" size={20} />
            <div>
              <h2 id="clash-title">Timetable clashes ({clashes.length})</h2>
              <p>
                Two classes' timetables put a lecture in the same hall at the same time. The hall counts as busy for
                both, so it's never booked by mistake. Ask the reps which one is right.
              </p>
            </div>
          </header>
          <ul className="ar-hall-alert-list">
            {clashes.map((c, i) => (
              <li key={i}>
                <div>
                  <p className="ar-hall-alert-name"><span className="ar-mono">{c.block} · </span>{c.hall} · {c.day}</p>
                  <p className="ar-hall-alert-meta">
                    {c.a.course} {c.a.start}–{c.a.end}, {c.a.rep}{c.a.class ? ` (${c.a.class})` : ""}
                    {"  ↔  "}
                    {c.b.course} {c.b.start}–{c.b.end}, {c.b.rep}{c.b.class ? ` (${c.b.class})` : ""}
                  </p>
                </div>
              </li>
            ))}
          </ul>
        </section>
      )}

      {!loading && blocks.length === 0 && (
        <section className="ar-card ar-hall-empty">
          <Icon name="domain" size={28} />
          <p>No blocks yet. Use “Add Block” to add the first one, e.g. BLOCK D, then add its halls.</p>
        </section>
      )}

      {blocks.map((block) => (
        <section key={block.id} className={`ar-card ar-table-card ar-block${block.is_restricted ? " is-restricted" : ""}`}
          aria-labelledby={`block-${block.id}`}>
          <header className="ar-block-head">
            <div>
              <h2 id={`block-${block.id}`}>
                {block.name}
                {block.is_restricted && <span className="ar-block-badge">RESTRICTED</span>}
              </h2>
              {block.note && <p className="ar-block-note">{block.note}</p>}
            </div>
            <div className="ar-row-actions">
              <IconButton icon="add" label={`Add a hall to ${block.name}`}
                onClick={() => setHallForm({ preset: { blockId: block.id } })} />
              <IconButton icon="layers" label={`Add a floor to ${block.name}`}
                onClick={() => setPlaceForm({ kind: "floor", block })} />
              <IconButton icon="edit" label={`Edit ${block.name}`} onClick={() => setPlaceForm({ kind: "block", place: block })} />
              {block.halls.length === 0 && (
                <IconButton icon="delete" label={`Delete ${block.name}`} tone="danger"
                  onClick={() => { setActionError(""); setDeleteTarget({ kind: "block", item: block }); }} />
              )}
            </div>
          </header>
          {block.floors.length > 0 && (
            <ul className="ar-floor-list" aria-label={`Floors of ${block.name}`}>
              {block.floors.map((floor) => (
                <li key={floor.id} className={`ar-floor${floor.is_restricted ? " is-restricted" : ""}`}>
                  <Icon name="layers" size={16} />
                  <span className="ar-floor-name">{floor.name}</span>
                  {floor.is_restricted && <span className="ar-block-badge">RESTRICTED</span>}
                  {floor.note && <span className="ar-floor-note">{floor.note}</span>}
                  <span className="ar-floor-count">{floor.halls} {floor.halls === 1 ? "hall" : "halls"}</span>
                  <span className="ar-row-actions">
                    <IconButton icon={floor.is_restricted ? "lock_open" : "block"} tone="amber"
                      label={floor.is_restricted ? `Open ${floor.name} of ${block.name} for booking` : `Restrict ${floor.name} of ${block.name}`}
                      onClick={() => toggleFloor(floor)} />
                    <IconButton icon="edit" label={`Edit ${floor.name} of ${block.name}`}
                      onClick={() => setPlaceForm({ kind: "floor", place: floor, block })} />
                    {floor.halls === 0 && (
                      <IconButton icon="delete" label={`Delete ${floor.name} of ${block.name}`} tone="danger"
                        onClick={() => { setActionError(""); setDeleteTarget({ kind: "floor", item: floor }); }} />
                    )}
                  </span>
                </li>
              ))}
            </ul>
          )}
          <div className="ar-table-scroll">
            <table className="ar-table">
              <thead>
                <tr>
                  <th>Hall</th>
                  <th>Floor</th>
                  <th>Status</th>
                  <th>On timetables</th>
                  <th className="is-right">Actions</th>
                </tr>
              </thead>
              <tbody>
                {block.halls.map((hall) => {
                  const look = hallState(hall, block);
                  return (
                    <tr key={hall.id}>
                      <td>
                        <span className="ar-term-name">{hall.name}</span>
                        {hall.note && <span className="ar-block-note">{hall.note}</span>}
                      </td>
                      <td className="ar-muted">{floorOf(hall, block)?.name || "—"}</td>
                      <td>
                        <span className={`ar-status is-${look.tone}`}>
                          <span className="ar-status-dot" />
                          {look.label}
                        </span>
                      </td>
                      <td className="ar-mono">{lectures(hall.lectures)}</td>
                      <td className="is-right">
                        <div className="ar-row-actions">
                          <IconButton icon={hall.is_restricted ? "lock_open" : "block"}
                            label={hall.is_restricted ? `Open ${hall.name} for booking` : `Restrict ${hall.name}`}
                            tone="amber" onClick={() => toggleHall(hall)} />
                          <IconButton icon="edit" label={`Edit ${hall.name}`} onClick={() => setHallForm({ hall })} />
                          {hall.bookings === 0 && (
                            <IconButton icon="delete" label={`Delete ${hall.name}`} tone="danger"
                              onClick={() => { setActionError(""); setDeleteTarget({ kind: "hall", item: hall }); }} />
                          )}
                        </div>
                      </td>
                    </tr>
                  );
                })}
                {block.halls.length === 0 && (
                  <tr>
                    <td colSpan={5} className="ar-table-empty">No halls in {block.name} yet.</td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
        </section>
      ))}

      {placeForm && (
        <PlaceForm kind={placeForm.kind} place={placeForm.place} blockId={placeForm.block?.id} blockName={placeForm.block?.name}
          onClose={() => setPlaceForm(null)} onSaved={saved} onApiError={onApiError} />
      )}
      {hallForm && (
        <HallForm hall={hallForm.hall} preset={hallForm.preset} blocks={blocks}
          onClose={() => setHallForm(null)} onSaved={saved} onApiError={onApiError} />
      )}
      {linkItem && (
        <LinkForm item={linkItem} blocks={blocks} onClose={() => setLinkItem(null)} onSaved={saved} onApiError={onApiError} />
      )}
      {deleteTarget && (
        <ConfirmDialog
          title={{ block: "Delete Block", floor: "Delete Floor", hall: "Delete Hall" }[deleteTarget.kind]}
          icon="delete"
          danger
          message={
            deleteTarget.kind !== "hall"
              ? `Delete ${deleteTarget.item.name}? This cannot be undone.`
              : `Delete ${deleteTarget.item.name}? Timetable lectures in it will be listed under “Halls not found” until it's added again.`
          }
          confirmLabel="Delete"
          busy={busy}
          error={actionError}
          onClose={() => setDeleteTarget(null)}
          onConfirm={() => runAction(() =>
            ({ block: deleteBlock, floor: deleteFloor, hall: deleteHall })[deleteTarget.kind](deleteTarget.item.id)
          )}
        />
      )}
    </div>
  );
}

export default HallsPage;
