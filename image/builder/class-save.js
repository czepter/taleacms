/* Talea – page builder, saving shared classes: a class is saved on its own (not with the draft), in turn, from the version the editor
 * started with; a change by somebody else meanwhile is asked about, like the draft's (core.js). */
import { D, T, state, ui, query, setState, conflictDialog } from './core.js';

/** Shared classes with changes the server does not have yet: name => the record being typed, its version the one it started from. */
export const unsavedClasses = {};
/** Takes the class list of an answer; a class being typed stays as it is, so its save meets whatever is newer on the server. */
export function takeClasses(classes) { D.classes = Object.assign({}, classes, unsavedClasses); }

const timers = {};
const edits = {};
const queues = {};
/** Requests for one class go one after another: each starts from the version the one before left. */
const inTurn = (name, request) => (queues[name] = (queues[name] || Promise.resolve()).then(request));

/** Somebody else changed the class meanwhile: "load newer" drops what was typed, "mine" sends the request again, based on theirs. */
function classConflict(name, record, j, again) {
	return conflictDialog(j, {
		explanation: T('Load the newer version (your changes to this class will be lost), or overwrite it with yours.'),
		newer: () => {
			clearTimeout(timers[name]);
			delete unsavedClasses[name];
			takeClasses(j.classes);
			setState(T('Newer version loaded'));
			if (state.editedClass === name) {
				if (!D.classes[name]) { state.editedClass = null; } // they deleted it
				ui.redrawRight();
			}
			ui.refreshPreview();
			return false;
		},
		mine: () => { record.version = j.version; return again(); },
	});
}

/** Sends what was typed into a class, if anything waits; true once the server has it. */
function send(name, cssError) {
	const record = unsavedClasses[name];
	if (!record) { return true; }
	const edit = edits[name];
	return query(D.urls.class, { name: name, style: JSON.stringify(record.style), css: record.css, version: record.version || 'new' }).then((j) => {
		if (j.conflict) { return classConflict(name, record, j, () => send(name, cssError)); }
		if (!j.ok) {
			if (!j.network && !j.signed_in) { setState(j.error, true); return false; }
			setState(j.error + ' ' + T('Changes are not saved yet, retrying in %s s.').replace('%s', 10), true);
			clearTimeout(timers[name]);
			timers[name] = setTimeout(() => inTurn(name, () => send(name, cssError)), 10000);
			return false;
		}
		record.version = (j.classes[name] || {}).version;
		if (edits[name] === edit) { delete unsavedClasses[name]; } // typed on while this was saving: the newer text stays
		takeClasses(j.classes);
		cssError.textContent = j.errors ? Object.values(j.errors).join(' ') : '';
		setState(j.errors ? T('Class saved with a warning') : T('Class saved – it applies on all pages'), !!j.errors);
		ui.refreshPreview();
		return true;
	});
}

/** Typed into the class: saved shortly, each class on its own timer – switching to another one does not cancel the previous one. */
export function saveClass(name, record, cssError) {
	edits[name] = (edits[name] || 0) + 1;
	D.classes[name] = unsavedClasses[name] = record; // the panel redrawn for another state reads what was typed, also before it is saved
	setState(T('Unsaved…'));
	clearTimeout(timers[name]);
	timers[name] = setTimeout(() => inTurn(name, () => send(name, cssError)), 500);
}

/** Renames in all builds and reloads the editor; what still waits to be saved goes first. */
export function renameClass(name, record, fresh, cssError) {
	const rename = () => query(D.urls.class, { name: name, new_name: fresh, version: record.version || 'new' }).then((j) => {
		if (j.conflict) { return classConflict(name, record, j, rename); }
		if (!j.ok) { setState(j.error, true); return false; }
		window.location.reload();
		return true;
	});
	clearTimeout(timers[name]);
	inTurn(name, () => Promise.resolve(send(name, cssError)).then((saved) => (saved ? rename() : false)));
}

export function deleteClass(name, record) {
	const drop = () => query(D.urls.class, { name: name, delete: '1', version: record.version || 'new' }).then((j) => {
		if (j.conflict) { return classConflict(name, record, j, drop); }
		if (!j.ok) { setState(j.error, true); return false; }
		delete unsavedClasses[name];
		takeClasses(j.classes);
		state.editedClass = null;
		ui.redrawRight();
		ui.refreshPreview();
		return true;
	});
	clearTimeout(timers[name]);
	inTurn(name, drop);
}
