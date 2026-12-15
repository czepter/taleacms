/* Talea – page builder, the display condition on the value of a choice field (Builder\Renderer::meetsConditions). It belongs to the
 * advanced panel of the inspector, but redraws only itself: a tick or a new operator must not move the panel or take the focus away. */
import { T, D, state, el, applyChange } from './core.js';

const OPS = ['equals', 'not_equals'];
let steps = 0;

/**
 * conditions.equals / not_equals hold {field: [options]}, the option as the collection defines it (only the label is translated).
 * The operator of a field without a stored condition is editor state only (state.choiceOps); the condition is written with the first tick
 * and removed with the last. A field with both operators stored (possible over MCP) gets a row for each. Returns the nodes to append.
 */
export function choiceConditionField(p, item) {
	const choices = (item ? item.fields : []).filter((f) => f.type === 'radio');
	const labels = D.option_labels && typeof D.option_labels === 'object' && !Array.isArray(D.option_labels) ? D.option_labels : {};
	const shown = (o) => (Object.hasOwn(labels, o) ? labels[o] : o);
	const holder = el('div', { class: 'bd-field' });
	const stored = (op, key) => { const c = p.conditions && p.conditions[op]; const v = c && typeof c === 'object' ? c[key] : null; return Array.isArray(v) ? v.map(String) : []; };
	// one undo step each (a key that never repeats): the copy of the conditions is changed, empty maps and an empty object are dropped
	const write = (mutate) => applyChange(() => {
		const c = Object.assign({}, p.conditions || {});
		OPS.forEach((op) => { if (c[op] && typeof c[op] === 'object') { c[op] = Object.assign({}, c[op]); } });
		mutate(c);
		OPS.forEach((op) => { if (c[op] && !Object.keys(c[op]).length) { delete c[op]; } });
		if (Object.keys(c).length) { p.conditions = c; } else { delete p.conditions; }
	}, 'choice-condition-' + (++steps));
	const put = (c, op, key, list) => { if (list.length) { c[op] = Object.assign({}, c[op], { [key]: list }); } else if (c[op]) { delete c[op][key]; } };
	// the block replaces itself; the scroll position stays and the focus goes back to the control (field + operator [+ option])
	const render = (focus) => {
		const scroller = holder.closest('.bd-panel');
		const top = scroller ? scroller.scrollTop : 0;
		holder.replaceChildren(...rows());
		holder.style.display = holder.childElementCount ? '' : 'none';
		if (scroller) { scroller.scrollTop = top; }
		if (!focus) { return; }
		const same = (c) => c.dataset.choiceField === focus.key;
		const controls = [...holder.querySelectorAll('[data-choice-field]')].filter(same);
		const target = controls.find((c) => c.dataset.choiceOp === focus.op && (c.dataset.choiceOption ?? null) === (focus.option ?? null)) || controls.find((c) => !c.dataset.choiceOption);
		if (target) { target.focus({ preventScroll: true }); }
	};
	const rows = () => {
		const keys = choices.map((f) => f.key);
		OPS.forEach((op) => Object.keys((p.conditions && p.conditions[op] && typeof p.conditions[op] === 'object' ? p.conditions[op] : {})).forEach((key) => { if (!keys.includes(key)) { keys.push(key); } }));
		const out = [];
		keys.forEach((key) => {
			const f = choices.find((x) => x.key === key);
			const ops = OPS.filter((op) => stored(op, key).length);
			const id = p.id + ':' + key;
			(ops.length ? ops : [state.choiceOps[id] || '']).forEach((op) => {
				const values = stored(op, key);
				const options = f ? f.options || [] : [];
				const all = options.concat(values.filter((v) => !options.includes(v)));
				const name = f ? f.label : T('%s (no longer a choice field)').replace('%s', () => key);
				const choose = (e) => {
					const to = e.target.value;
					if (to === op) { return; }
					if (!values.length) { // only opens (or closes) the options: nothing stored, so no undo step
						if (to) { state.choiceOps[id] = to; } else { delete state.choiceOps[id]; }
						render({ key: key, op: to });
						return;
					}
					delete state.choiceOps[id];
					write((c) => { put(c, op, key, []); if (to) { put(c, to, key, stored(to, key).concat(values.filter((v) => !stored(to, key).includes(v)))); } });
					render({ key: key, op: to });
				};
				out.push(el('div', { class: 'bd-field bd-choice-condition', role: 'group', 'aria-label': name },
					el('label', {}, el('span', {}, name),
						el('select', { name: 'choice_' + key, 'data-choice-field': key, 'data-choice-op': op, onchange: choose },
							[['', T('Always')], ['equals', T('Is one of')], ['not_equals', T('Is not')]].map(([v, n]) => el('option', { value: v, selected: v === op }, n)))),
					op ? all.map((o) => el('label', { class: 'bd-tick' }, el('input', { type: 'checkbox', 'data-choice-field': key, 'data-choice-op': op, 'data-choice-option': o, checked: values.includes(o), onchange: (e) => {
						const next = all.filter((v) => (v === o ? e.target.checked : values.includes(v)));
						if (next.length) { delete state.choiceOps[id]; } else { state.choiceOps[id] = op; } // the last tick off keeps the row open
						write((c) => put(c, op, key, next));
						render({ key: key, op: op, option: o });
					} }), options.includes(o) ? shown(o) : T('%s (no longer an option)').replace('%s', () => shown(o)))) : null));
			});
		});
		return out.length ? [el('span', {}, T('Only by the value of a choice field')), ...out] : [];
	};
	holder.replaceChildren(...rows());
	return holder.childElementCount ? [holder] : [];
}
