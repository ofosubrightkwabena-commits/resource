import { useCallback, useEffect, useRef, useState } from 'react';
import Preview from '../components/preview';
import { apiRequest, apiUpload } from '../services/api';
import '/src/styles/OnBoard.css';

// Onboarding: the rep uploads one screenshot of the class timetable, the reader pulls the
// lectures out of it, the rep corrects them, and the timetable is saved.
// Once the admin has imported the school's timetable for the semester, there is nothing to
// upload: the rep picks (or types) their class group instead (GroupPicker).

const ALLOWED_TYPES = ['image/png', 'image/jpeg', 'image/webp'];
const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
const FIELDS = ['day', 'start_time', 'end_time', 'course_code', 'course_title', 'block', 'hall', 'lecturer'];
const POLL_MS = 2000;
const CHECK_DELAY_MS = 600;
const MAX_ROWS = 80;

function formatSize(bytes) {
    const kb = bytes / 1024;
    if (kb < 1024) {
        return `${kb.toFixed(2)} KB`;
    }
    return `${(kb / 1024).toFixed(2)} MB`;
}

function plural(n, one, many = `${one}s`) {
    return `${n} ${n === 1 ? one : many}`;
}

let nextKey = 1;
function withKey(row) {
    return { key: nextKey++, ...row };
}

function blankRow() {
    return withKey({ day: 'Monday', start_time: '', end_time: '', course_code: '', course_title: '',
        block: '', hall: '', lecturer: '', check: null });
}

function plainRows(rows) {
    return rows.map((row) => Object.fromEntries(FIELDS.map((f) => [f, row[f] ?? ''])));
}

// Opened from Account Settings to replace a saved timetable.
function replaceMode() {
    return new URLSearchParams(window.location.search).get('replace') === '1';
}

function formatSavedDate(value) {
    if (!value) return '';
    const date = new Date(`${value.replace(' ', 'T')}Z`); // stored in UTC
    return Number.isNaN(date.getTime()) ? '' : date.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
}

function goToSignIn() {
    window.location.replace('/public/userin.html');
}

// The messages for one row's check, errors first.
function rowFlags(check) {
    if (!check) return [];
    const flags = check.errors.map((text) => ({ tone: 'error', text }));
    if (check.weekend) {
        flags.push({ tone: 'muted', text: "Weekend lecture: it won't be saved. Free halls are worked out for Monday to Friday." });
        return flags;
    }
    if (check.hall && !check.hall.found && flags.length === 0) {
        flags.push({ tone: 'warn', text: "This hall isn't on the hall list yet. It will be saved, and the admin will add the hall." });
    }
    if (check.hall?.found && check.hall.hidden) {
        flags.push({ tone: 'muted', text: `${check.hall.name} (${check.hall.block}) is restricted, so it never shows as free.` });
    }
    for (const clash of check.clashes ?? []) {
        const who = clash.class ? `${clash.class}, ` : '';
        flags.push({ tone: 'warn', text: `Another class (${who}${clash.course} ${clash.start}–${clash.end}) is in this hall at the same time. Check the hall and times; if they're right, save it and the admin will sort it out.` });
    }
    if (check.overlaps) {
        flags.push({ tone: 'warn', text: 'This overlaps another lecture on your timetable.' });
    }
    return flags;
}

// School timetable mode: choose the class group from the list or type it.
function GroupPicker({ info, busy, error, onSave }) {
    const school = info.school_timetable;
    const currentGroup = info.current?.class_group ?? null;
    const [name, setName] = useState(school.suggested_group ?? '');
    const key = (text) => text.toUpperCase().replace(/[^A-Z0-9]/g, '');
    const exact = school.groups.find((g) => g.name.toUpperCase() === name.trim().toUpperCase());
    const loose = exact ? [exact] : school.groups.filter((g) => key(g.name) === key(name) && key(name) !== '');
    const match = loose.length === 1 ? loose[0] : null;
    const unchanged = currentGroup !== null && match !== null && match.name === currentGroup;

    const submit = (event) => {
        event.preventDefault();
        if (name.trim() !== '' && !busy && !unchanged) onSave(name.trim());
    };

    return (
        <form id="container" className="ob-group" onSubmit={submit}>
            <div id="instruction_1">
                <h2>{currentGroup ? 'Change your class group' : 'Choose your class group'}</h2>
                <p>
                    The admin has added the school's timetable for {info.semester_name ?? 'this semester'}, so there is
                    nothing to upload. Pick your class group from the list, or type it as it appears on the school
                    timetable. Your lectures come from it.
                </p>
            </div>
            <label className="ob-group-label" htmlFor="ob-group-input">Class group</label>
            <input
                id="ob-group-input"
                className="ob-group-input"
                list="ob-group-list"
                value={name}
                placeholder={school.groups[0]?.name ?? '100L-BACOMM'}
                autoComplete="off"
                onChange={(event) => setName(event.target.value)}
            />
            <datalist id="ob-group-list">
                {school.groups.map((g) => <option key={g.name} value={g.name}>{plural(g.lectures, 'lecture')}</option>)}
            </datalist>
            {school.suggested_group && school.suggested_from_screenshot && name === school.suggested_group && (
                <p className="ob-note">Suggested from the screenshot you uploaded. Change it if it isn't your class.</p>
            )}
            {match && (
                <p className="ob-note">
                    {match.lectures === 0
                        ? `${match.name} has no Monday to Friday lectures with a hall on the school timetable.`
                        : `${match.name}: ${plural(match.lectures, 'lecture')} a week.`}
                    {unchanged && ' This is your class group now.'}
                </p>
            )}
            {!match && loose.length > 1 && (
                <p className="ob-note">Several class groups match: {loose.map((g) => g.name).join(', ')}. Pick one from the list.</p>
            )}
            {error && <p className="ob-error" role="alert">{error}</p>}
            <button className="submit" type="submit" disabled={busy || name.trim() === '' || unchanged}>
                {busy ? 'Saving…' : 'Save class group'}
            </button>
        </form>
    );
}

function DropZone({ disabled, onFile }) {
    const [over, setOver] = useState(false);
    const depth = useRef(0);
    const inputRef = useRef(null);
    const active = over && !disabled;

    // Entering a child of the zone fires dragleave on the zone, so count the levels.
    const enter = (event) => {
        event.preventDefault();
        depth.current += 1;
        setOver(true);
    };
    const leave = (event) => {
        event.preventDefault();
        depth.current = Math.max(0, depth.current - 1);
        if (depth.current === 0) setOver(false);
    };
    const drop = (event) => {
        event.preventDefault();
        depth.current = 0;
        setOver(false);
        if (disabled) return;
        const files = event.dataTransfer?.files;
        onFile(files && files.length ? files[0] : null, files ? files.length : 0);
    };
    const choose = (event) => {
        const file = event.target.files?.[0] ?? null;
        event.target.value = ''; // so choosing the same file again still fires
        if (file) onFile(file, 1);
    };

    return (
        <div
            className={`dropzone ${active ? 'dp' : ''} ${disabled ? 'dropzone-off' : ''}`}
            onDragEnter={enter}
            onDragOver={(event) => event.preventDefault()}
            onDragLeave={leave}
            onDrop={drop}
        >
            <div className={`svg ${active ? 'svgbg' : ''}`}>
                <svg xmlns="http://www.w3.org/2000/svg" width="1.5em" height="1.5em" viewBox="0 0 48 48" aria-hidden="true">
                    <g className={active ? 'svgst' : ''} fill="none" stroke="#808080" strokeLinecap="round" strokeLinejoin="round" strokeWidth={4}>
                        <path d="M24.008 41L24 23m16.518 11.316A9.21 9.21 0 0 0 44 24c-1.213-3.83-4.93-5.929-8.947-5.925h-2.321a14.737 14.737 0 1 0-25.31 13.429"></path>
                        <path d="M30.364 27.636L24 21.272l-6.364 6.364"></path>
                    </g>
                </svg>
            </div>
            <div id="text_area">
                <p id="instruction_2">Drag & drop the screenshot here</p>
                <p id="e">or</p>
            </div>
            <button type="button" id="browsebtn" disabled={disabled} onClick={() => inputRef.current?.click()}>
                Browse files
            </button>
            <input
                ref={inputRef}
                className="file_input"
                type="file"
                accept={ALLOWED_TYPES.join(',')}
                onChange={choose}
                hidden
            />
        </div>
    );
}

function RowGroup({ tone, flags, children }) {
    return (
        <>
            <tr className={`ob-row ${tone ? `ob-row-${tone}` : ''} ${flags.length ? 'ob-row-flagged' : ''}`}>{children}</tr>
            {flags.length > 0 && (
                <tr className={`ob-flags ${tone ? `ob-row-${tone}` : ''}`}>
                    <td colSpan={9}>
                        <ul>
                            {flags.map((flag, i) => <li key={i} className={`ob-flag ob-flag-${flag.tone}`}>{flag.text}</li>)}
                        </ul>
                    </td>
                </tr>
            )}
        </>
    );
}

function ReviewTable({ rows, onChange, onDelete }) {
    return (
        <div className="ob-table-wrap">
            <table className="ob-table">
                <thead>
                    <tr>
                        <th>Day</th>
                        <th>Start</th>
                        <th>End</th>
                        <th>Course code</th>
                        <th>Course title</th>
                        <th>Block</th>
                        <th>Hall</th>
                        <th>Lecturer</th>
                        <th><span className="ob-sr">Remove</span></th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row, index) => {
                        const flags = rowFlags(row.check);
                        const tone = flags.some((f) => f.tone === 'error') ? 'error'
                            : row.check?.weekend ? 'muted'
                            : flags.some((f) => f.tone === 'warn') ? 'warn' : '';
                        const input = (field, label, extra = {}) => (
                            <input
                                value={row[field]}
                                aria-label={`${label}, lecture ${index + 1}`}
                                onChange={(event) => onChange(row.key, field, event.target.value)}
                                {...extra}
                            />
                        );
                        return (
                            <RowGroup key={row.key} tone={tone} flags={flags}>
                                <td>
                                    <select
                                        value={DAYS.includes(row.day) ? row.day : ''}
                                        aria-label={`Day, lecture ${index + 1}`}
                                        onChange={(event) => onChange(row.key, 'day', event.target.value)}
                                    >
                                        {!DAYS.includes(row.day) && <option value="">{row.day || 'Choose…'}</option>}
                                        {DAYS.map((day) => <option key={day} value={day}>{day}</option>)}
                                    </select>
                                </td>
                                <td className="ob-time">{input('start_time', 'Start time', { placeholder: '08:00' })}</td>
                                <td className="ob-time">{input('end_time', 'End time', { placeholder: '10:00' })}</td>
                                <td className="ob-code">{input('course_code', 'Course code', { placeholder: 'CSC 201' })}</td>
                                <td>{input('course_title', 'Course title')}</td>
                                <td>{input('block', 'Block', { placeholder: 'BLOCK D' })}</td>
                                <td>{input('hall', 'Hall', { placeholder: '2ND FLOOR HALL A' })}</td>
                                <td>{input('lecturer', 'Lecturer')}</td>
                                <td>
                                    <button type="button" className="ob-remove" onClick={() => onDelete(row.key)}
                                        aria-label={`Remove lecture ${index + 1}`} title="Remove this lecture">
                                        ×
                                    </button>
                                </td>
                            </RowGroup>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}

function OnBoard() {
    const [phase, setPhase] = useState('loading'); // loading | blocked | pick | group | reading | review | saved
    const [info, setInfo] = useState(null);          // timetable-state
    const [pageError, setPageError] = useState('');
    const [signingOut, setSigningOut] = useState(false);

    // Choosing the screenshot
    const [file, setFile] = useState(null);
    const [fileOk, setFileOk] = useState(false);
    const [message, setMessage] = useState('');
    const [imgPrev, setImgPrev] = useState(null);
    const [skeleton, setSkeleton] = useState(false);
    const [content, setContent] = useState(false);
    const [uploadError, setUploadError] = useState('');
    const [busy, setBusy] = useState(false);
    const skeletonTimer = useRef(null);
    const urlRef = useRef(null);

    // Reading and review
    const [uploadId, setUploadId] = useState(null);
    const [progress, setProgress] = useState('');
    const [rows, setRows] = useState([]);
    const [warnings, setWarnings] = useState([]);
    const [version, setVersion] = useState(0);
    const [checking, setChecking] = useState(false);
    const [checkedVersion, setCheckedVersion] = useState(0);
    const [submitError, setSubmitError] = useState('');
    const [summary, setSummary] = useState(null);
    const [zoom, setZoom] = useState(false);

    const maxMb = info?.max_mb ?? 5;

    const loadState = useCallback(() => apiRequest('timetable-state').then(
        (data) => {
            // Reps with this semester's timetable use the dashboard; they replace it from
            // Account Settings, which opens this page with ?replace=1.
            if (!data.needs_timetable && !replaceMode()) {
                window.location.replace('/dashboard');
                return;
            }
            setInfo(data);
            if (!data.semester) {
                setPageError("There is no active semester yet, so timetables can't be uploaded. Please try again later.");
                setPhase('blocked');
                return;
            }
            if (data.school_timetable) {
                setPhase('group');
                return;
            }
            const pending = data.in_progress;
            if (pending && (pending.status === 'processing' || pending.status === 'extracted')) {
                setUploadId(pending.upload_id);
                setProgress('Checking on your last upload…');
                setPhase('reading');
                return;
            }
            setPhase('pick');
        },
        (error) => {
            if (error.status === 401) {
                goToSignIn();
                return;
            }
            setPageError(error.message);
            setPhase('blocked');
        },
    ), []);

    useEffect(() => {
        loadState();
    }, [loadState]);

    // A file dropped beside the drop zone must not open in the browser.
    useEffect(() => {
        const stop = (event) => event.preventDefault();
        window.addEventListener('dragover', stop);
        window.addEventListener('drop', stop);
        return () => {
            window.removeEventListener('dragover', stop);
            window.removeEventListener('drop', stop);
        };
    }, []);

    // Free the preview image and the timer when the page goes away.
    useEffect(() => () => {
        clearTimeout(skeletonTimer.current);
        if (urlRef.current) URL.revokeObjectURL(urlRef.current);
    }, []);

    const showPreview = (chosen) => {
        if (urlRef.current) URL.revokeObjectURL(urlRef.current);
        urlRef.current = URL.createObjectURL(chosen);
        setImgPrev(urlRef.current);
        clearTimeout(skeletonTimer.current);
        setSkeleton(true);
        setContent(false);
        skeletonTimer.current = setTimeout(() => {
            setSkeleton(false);
            setContent(true);
        }, 700);
    };

    const handleFile = (chosen, count) => {
        setUploadError('');
        if (!chosen) {
            setUploadError('Drop an image file from your computer.');
            return;
        }
        const badType = !ALLOWED_TYPES.includes(chosen.type);
        const tooBig = chosen.size > maxMb * 1024 * 1024;
        if (badType && tooBig) {
            setMessage(`Rejected: Use a PNG, JPG or WebP screenshot of up to ${maxMb} MB.`);
        } else if (badType) {
            setMessage('Rejected: Invalid file type. Use a PNG, JPG or WebP screenshot.');
        } else if (tooBig) {
            setMessage(`Rejected: Large file size. The limit is ${maxMb} MB.`);
        } else {
            setMessage('Accepted File');
        }
        setFile(chosen);
        setFileOk(!badType && !tooBig);
        if (count > 1) setUploadError('Only one screenshot can be uploaded, so the first one was taken.');
        showPreview(chosen);
    };

    const startUpload = async () => {
        if (!file || !fileOk || busy) return;
        setBusy(true);
        setUploadError('');
        try {
            const data = await apiUpload('timetable-upload', 'image', file);
            setUploadId(data.upload_id);
            setProgress('Sending your timetable to the reader…');
            setPhase('reading');
        } catch (error) {
            if (error.status === 401) {
                goToSignIn();
                return;
            }
            setUploadError(error.message);
            if (error.status === 429) setInfo((prev) => prev && { ...prev, uploads_left_today: 0 });
        } finally {
            setBusy(false);
        }
    };

    // Ask how the reading is going every 2 seconds.
    useEffect(() => {
        if (phase !== 'reading' || !uploadId) return undefined;
        let stopped = false;
        let timer = null;
        let misses = 0;

        const poll = async () => {
            try {
                const data = await apiRequest(`timetable-status?upload_id=${uploadId}`);
                if (stopped) return;
                misses = 0;
                if (data.status === 'queued') {
                    const ahead = data.position > 0 ? `${plural(data.position, 'timetable')} ahead of yours` : 'yours is next';
                    const wait = data.estimated_seconds ? `, about ${data.estimated_seconds} seconds` : '';
                    setProgress(`Waiting for the reader: ${ahead}${wait}.`);
                } else if (data.status === 'running') {
                    setProgress('Reading the timetable… this usually takes under a minute.');
                } else if (data.status === 'extracted') {
                    setRows(data.rows.map((row) => withKey(row)));
                    setWarnings(data.warnings ?? []);
                    setPhase('review');
                    return;
                } else if (data.status === 'failed') {
                    setUploadError(data.error);
                    loadState(); // back to choosing, with the uploads left today
                    return;
                } else {
                    // Already saved, e.g. in another tab.
                    window.location.assign('/dashboard');
                    return;
                }
            } catch (error) {
                if (stopped) return;
                if (error.status === 401) {
                    goToSignIn();
                    return;
                }
                if (error.status === 404) {
                    setUploadError(error.message);
                    setPhase('pick');
                    return;
                }
                misses += 1;
                if (misses >= 3) setProgress(`${error.message} Still trying…`);
            }
            timer = setTimeout(poll, POLL_MS);
        };
        poll();
        return () => {
            stopped = true;
            clearTimeout(timer);
        };
    }, [phase, uploadId, loadState]);

    // Check the rows again a moment after the rep stops typing.
    const rowsRef = useRef(rows);
    useEffect(() => { rowsRef.current = rows; }, [rows]);
    useEffect(() => {
        if (phase !== 'review' || version === 0) return undefined;
        let stale = false;
        const forVersion = version;
        const timer = setTimeout(async () => {
            setChecking(true);
            try {
                const sent = rowsRef.current;
                const data = await apiRequest('timetable-check', { method: 'POST', body: { rows: plainRows(sent) } });
                if (stale) return;
                setRows((current) => current.map((row, i) => (
                    sent[i] && sent[i].key === row.key ? { ...row, check: data.rows[i].check } : row
                )));
            } catch (error) {
                if (stale) return;
                if (error.status === 401) goToSignIn();
                else setSubmitError(error.message);
            } finally {
                if (!stale) {
                    setChecking(false);
                    setCheckedVersion(forVersion);
                }
            }
        }, CHECK_DELAY_MS);
        return () => {
            stale = true;
            clearTimeout(timer);
            setChecking(false);
        };
    }, [version, phase]);

    const changed = () => {
        setSubmitError('');
        setVersion((v) => v + 1);
    };
    const editRow = (key, field, value) => {
        setRows((current) => current.map((row) => (row.key === key ? { ...row, [field]: value } : row)));
        changed();
    };
    const deleteRow = (key) => {
        setRows((current) => current.filter((row) => row.key !== key));
        changed();
    };
    const addRow = () => {
        setRows((current) => [...current, blankRow()]);
        changed();
    };

    const startOver = async () => {
        setBusy(true);
        try {
            await apiRequest('timetable-discard', { method: 'POST', body: { upload_id: uploadId } });
        } catch (error) {
            if (error.status === 401) {
                goToSignIn();
                return;
            }
            // Otherwise carry on: a new upload is resumed in its place anyway.
        } finally {
            setBusy(false);
        }
        setRows([]);
        setWarnings([]);
        setUploadId(null);
        setSubmitError('');
        setVersion(0);
        setCheckedVersion(0);
        setPhase('loading');
        loadState();
    };

    const needFixing = rows.filter((row) => !row.check || row.check.errors.length > 0).length;
    const weekdayRows = rows.filter((row) => row.check && !row.check.weekend && row.check.errors.length === 0).length;
    const pendingCheck = checking || version !== checkedVersion;
    const canSave = !busy && !pendingCheck && needFixing === 0 && weekdayRows > 0;

    const submitTimetable = async () => {
        if (!canSave) return;
        setBusy(true);
        setSubmitError('');
        try {
            const data = await apiRequest('timetable-submit', {
                method: 'POST',
                body: { upload_id: uploadId, rows: plainRows(rows) },
            });
            setSummary(data);
            setPhase('saved');
        } catch (error) {
            if (error.status === 401) {
                goToSignIn();
                return;
            }
            setSubmitError(error.message);
            setVersion((v) => v + 1); // check again, so the rows show what the server found
        } finally {
            setBusy(false);
        }
    };

    const saveGroup = async (group) => {
        setBusy(true);
        setSubmitError('');
        try {
            const data = await apiRequest('timetable-choose-group', { method: 'POST', body: { group } });
            setSummary(data);
            setPhase('saved');
        } catch (error) {
            if (error.status === 401) {
                goToSignIn();
                return;
            }
            setSubmitError(error.message);
        } finally {
            setBusy(false);
        }
    };

    const signOut = async () => {
        setSigningOut(true);
        try {
            const data = await apiRequest('logout', { method: 'POST' });
            window.location.assign(data.redirect ?? '/public/userin.html');
        } catch {
            setSigningOut(false);
            setPageError("Couldn't sign out. Please try again.");
        }
    };

    const header = (
        <header className="ob-header">
            <div>
                <p className="ob-brand">WIUC Resource Finder</p>
                <h1>Your class timetable</h1>
            </div>
            <div className="ob-header-links">
                {info && !info.needs_timetable && phase !== 'saved' && <a className="ob-link" href="/dashboard">Back to the dashboard</a>}
                <button type="button" className="ob-link" onClick={signOut} disabled={signingOut}>
                    {signingOut ? 'Signing out…' : 'Sign out'}
                </button>
            </div>
        </header>
    );

    if (phase === 'loading') {
        return <div className="ob-page">{header}<p className="ob-note">Loading…</p></div>;
    }

    if (phase === 'blocked') {
        return (
            <div className="ob-page">
                {header}
                <div className="ob-alert ob-alert-error" role="alert">{pageError}</div>
                <button type="button" className="ob-secondary" onClick={() => { setPhase('loading'); loadState(); }}>
                    Try again
                </button>
            </div>
        );
    }

    if (phase === 'saved' && summary?.class_group) {
        const s = summary;
        return (
            <div className="ob-page">
                {header}
                <section className="ob-card ob-summary" aria-live="polite">
                    <h2>Your class group is saved</h2>
                    <ul>
                        <li>You're in {s.class_group}: {plural(s.saved, 'lecture')} from the school timetable.</li>
                        {s.releases_dropped > 0 && (
                            <li>{plural(s.releases_dropped, 'lecture')} you had passed on {s.releases_dropped === 1 ? "isn't" : "aren't"} in this class group, so {s.releases_dropped === 1 ? 'it was' : 'they were'} taken off Pass it on.</li>
                        )}
                    </ul>
                    <button type="button" className="ob-primary" onClick={() => window.location.assign(s.redirect || '/dashboard')}>
                        Go to the dashboard
                    </button>
                </section>
            </div>
        );
    }

    if (phase === 'saved' && summary) {
        const s = summary;
        return (
            <div className="ob-page">
                {header}
                <section className="ob-card ob-summary" aria-live="polite">
                    <h2>Your timetable is saved</h2>
                    <ul>
                        <li>{plural(s.saved, 'lecture')} saved.</li>
                        {s.replaced && <li>It replaces the timetable you had before.</li>}
                        {s.weekend_skipped > 0 && (
                            <li>{plural(s.weekend_skipped, 'weekend lecture')} {s.weekend_skipped === 1 ? "wasn't" : "weren't"} saved.</li>
                        )}
                        {s.halls_not_found > 0 && (
                            <li>{plural(s.halls_not_found, 'lecture')} {s.halls_not_found === 1 ? 'is' : 'are'} in a hall that isn't on the hall list yet. The admin will add it.</li>
                        )}
                        {s.clashes > 0 && (
                            <li>{plural(s.clashes, 'lecture')} {s.clashes === 1 ? 'shares' : 'share'} a hall with another class at the same time. The admin can see this and will sort it out.</li>
                        )}
                        {s.releases_dropped > 0 && (
                            <li>{plural(s.releases_dropped, 'lecture')} you had passed on {s.releases_dropped === 1 ? 'was' : 'were'} on your old timetable, so {s.releases_dropped === 1 ? 'it was' : 'they were'} taken off Pass it on.</li>
                        )}
                    </ul>
                    <button type="button" className="ob-primary" onClick={() => window.location.assign(s.redirect || '/dashboard')}>
                        Go to the dashboard
                    </button>
                </section>
            </div>
        );
    }

    if (phase === 'reading') {
        return (
            <div className="ob-page">
                {header}
                <section className="ob-card ob-reading" aria-live="polite">
                    <span className="ob-spinner" aria-hidden="true"></span>
                    <p>{progress}</p>
                    <p className="ob-note">If you close this page, the reading carries on and you can come back to it.</p>
                </section>
            </div>
        );
    }

    if (phase === 'review') {
        return (
            <div className="ob-page ob-page-wide">
                {header}
                <p className="ob-intro">
                    Check each lecture against your screenshot and correct anything that was read wrongly.
                    Lectures marked in red must be fixed before you can save.
                </p>
                {warnings.length > 0 && (
                    <div className="ob-alert ob-alert-info">
                        <p>Notes from the reader:</p>
                        <ul>{warnings.map((w, i) => <li key={i}>{w}</li>)}</ul>
                    </div>
                )}
                <div className={`ob-review ${imgPrev ? '' : 'ob-review-noimage'}`}>
                    {imgPrev && (
                        <figure className={`ob-image ${zoom ? 'ob-image-zoom' : ''}`}>
                            <button type="button" className="ob-link" onClick={() => setZoom((z) => !z)}>
                                {zoom ? 'Fit to the panel' : 'Show full size'}
                            </button>
                            <div className="ob-image-frame">
                                <img src={imgPrev} alt="Your timetable screenshot" />
                            </div>
                        </figure>
                    )}
                    <div className="ob-rows">
                        {!imgPrev && (
                            <p className="ob-note">The screenshot isn't shown after the page reloads. Open it beside this page to compare.</p>
                        )}
                        {rows.length === 0 ? (
                            <p className="ob-empty">No lectures were found in the screenshot. Add them below, or upload a clearer screenshot.</p>
                        ) : (
                            <ReviewTable rows={rows} onChange={editRow} onDelete={deleteRow} />
                        )}
                        <button type="button" className="ob-secondary" onClick={addRow} disabled={rows.length >= MAX_ROWS}>
                            Add a lecture
                        </button>
                    </div>
                </div>
                <footer className="ob-actions">
                    <p className="ob-status" role="status">
                        {pendingCheck ? 'Checking…'
                            : needFixing > 0 ? `${plural(needFixing, 'lecture')} still ${needFixing === 1 ? 'needs' : 'need'} fixing.`
                            : weekdayRows === 0 ? 'Add at least one Monday to Friday lecture.'
                            : `${plural(weekdayRows, 'lecture')} ready to save.`}
                    </p>
                    {submitError && <p className="ob-error" role="alert">{submitError}</p>}
                    <div className="ob-action-buttons">
                        <button type="button" className="ob-secondary" onClick={startOver} disabled={busy}>
                            Upload a different screenshot
                        </button>
                        <button type="button" className="ob-primary" onClick={submitTimetable} disabled={!canSave}>
                            {busy ? 'Saving…' : 'Save timetable'}
                        </button>
                    </div>
                </footer>
            </div>
        );
    }

    if (phase === 'group') {
        const hadScreenshot = info.needs_timetable && info.school_timetable.suggested_from_screenshot && info.school_timetable.suggested_group;
        return (
            <div className="ob-page">
                {header}
                {info.needs_timetable && info.returning && (
                    <div className="ob-alert ob-alert-info">
                        {hadScreenshot
                            ? `The school's timetable is now used for every class in ${info.semester_name ?? 'this semester'}, in place of the screenshots reps uploaded. Choose your class group to keep using the app.`
                            : `Choose your class group for ${info.semester_name ?? 'this semester'} to keep using the app.`}
                    </div>
                )}
                <GroupPicker info={info} busy={busy} error={submitError} onSave={saveGroup} />
            </div>
        );
    }

    // phase === 'pick'
    const left = info?.uploads_left_today ?? 0;
    return (
        <div className="ob-page">
            {header}
            {info && !info.needs_timetable && info.current && (
                <div className="ob-alert ob-alert-info">
                    You're replacing your timetable for {info.semester_name} ({plural(info.current.lectures, 'lecture')}
                    {formatSavedDate(info.current.saved_at) && `, saved ${formatSavedDate(info.current.saved_at)}`}).
                    It stays in use until you save the new one.
                </div>
            )}
            {info?.needs_timetable && info.current?.entered_by_admin && (
                <div className="ob-alert ob-alert-info">
                    The admin entered your timetable for you ({plural(info.current.lectures, 'lecture')}).
                    Upload your own screenshot to start using the app; it replaces the admin's copy.
                </div>
            )}
            {info?.needs_timetable && info.returning && !info.current?.entered_by_admin && (
                <div className="ob-alert ob-alert-info">
                    A new semester has started{info.semester_name ? ` (${info.semester_name})` : ''}.
                    Upload your class timetable for this semester to keep using the app.
                </div>
            )}
            <div id="container">
                <div id="instruction_1">
                    <h2>Upload your timetable</h2>
                    <p id="accepted_formats">One screenshot of the whole week: PNG, JPG or WebP, up to {maxMb} MB.</p>
                </div>
                <DropZone disabled={busy || left === 0} onFile={handleFile} />
                {uploadError && <p className="ob-error" role="alert">{uploadError}</p>}
                <p className="ob-note">
                    {left === 0
                        ? "You've used today's uploads. Please try again tomorrow."
                        : `${plural(left, 'upload')} left today.`}
                </p>
                <button className="submit" type="button" onClick={startUpload} disabled={!fileOk || busy || left === 0}>
                    {busy ? 'Uploading…' : 'Submit image'}
                </button>
            </div>
            {file && (
                <Preview name={file.name} size={formatSize(file.size)} type={file.type}
                    imgPrev={imgPrev} message={message} skeleton={skeleton} content={content} />
            )}
        </div>
    );
}
export default OnBoard
