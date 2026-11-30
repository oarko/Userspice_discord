/* Discord plugin panels (UsDiscord::panel()). Vanilla JS, Bootstrap 5 classes, no inline handlers (CSP-safe).
 * All text from the server is inserted with textContent / DOM nodes, never innerHTML. */
(() => {
  'use strict';

  /* ---------------------------------------------------------------- DOM helper */
  function h(tag, attrs, ...kids) {
    const el = document.createElement(tag);
    for (const [k, v] of Object.entries(attrs || {})) {
      if (v === null || v === undefined || v === false) continue;
      if (k === 'class') el.className = v;
      else if (k === 'text') el.textContent = v;
      else if (k === 'on') for (const [ev, fn] of Object.entries(v)) el.addEventListener(ev, fn);
      else if (k === 'dataset') Object.assign(el.dataset, v);
      else if (k === 'value') el.value = v;
      else if (k === 'checked' || k === 'disabled' || k === 'selected' || k === 'multiple') el[k] = !!v;
      else el.setAttribute(k, v === true ? '' : String(v));
    }
    for (const kid of kids.flat(Infinity)) {
      if (kid === null || kid === undefined || kid === false) continue;
      el.appendChild(kid instanceof Node ? kid : document.createTextNode(String(kid)));
    }
    return el;
  }
  const clear = (el) => { while (el.firstChild) el.removeChild(el.firstChild); return el; };
  const clone = (o) => JSON.parse(JSON.stringify(o));
  const fmtBytes = (b) => b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : b >= 1024 ? Math.round(b / 1024) + ' KB' : b + ' B';
  const COMMON_EMOJI = ['👍', '👎', '🎉', '🚀', '✅', '❌', '⚠️', '🔥', '👀', '❤️', '😄', '🤔', '🐛', '📦', '🔒', '📝', '⭐', '💬', '📣', '🛠️', '🧪', '📌', '⏰', '💡'];
  const EMOJI_RE = /<(a?):([A-Za-z0-9_~]{1,32}):(\d{5,20})>/g;
  const EDITABLE_ALL = ['enabled', 'name', 'channel', 'filters', 'content', 'embeds', 'poll', 'files', 'mentions', 'options', 'event'];

  /* ---------------------------------------------------------------- Panel */
  class Panel {
    constructor(root) {
      this.root = root;
      this.pid = root.dataset.usdPanel;
      this.endpoint = root.dataset.endpoint;
      this.token = root.dataset.token;
      this.meta = null;
      this.guilds = null;
      this.channels = {};
      this.emojis = {};
      this.lastField = null;
      this.event = null;
      this.editing = null;
      this.logState = { page: 1, status: '', event: '', search: '' };
      this.fileState = { page: 1, scope: 'library', search: '' };
      this.fileInfo = {};   // library key -> file info (thumbnails, names), filled as files are seen
      this.fileEndpoint = this.endpoint.replace(/panel\.php$/, 'file.php');
    }

    /** URL of a file for <img>/download links; the panel id authorises it (see parsers/file.php). */
    fileUrl(f, download = false) {
      const q = new URLSearchParams({ pid: this.pid });
      if (f.key) q.set('key', f.key); else q.set('id', f.id);
      if (download) q.set('download', '1');
      if (f.sha256) q.set('v', f.sha256.slice(0, 8));
      else if (f.updated_at) q.set('v', f.updated_at);
      return this.fileEndpoint + '?' + q.toString();
    }
    rememberFiles(list) { for (const f of list || []) if (f && f.key) this.fileInfo[f.key] = f; }

    /** Thumbnail (image) or file-type badge. */
    thumb(f, cls = 'usd-thumb') {
      const box = h('div', { class: cls });
      const ext = ((f.filename || '').split('.').pop() || 'file').slice(0, 5).toUpperCase();
      const badge = () => h('span', { class: 'usd-ext', text: ext });
      if (f.is_image && this.meta.scope.library !== false) {
        const img = h('img', { src: this.fileUrl(f), alt: f.filename || '', loading: 'lazy' });
        img.addEventListener('error', () => { img.replaceWith(badge()); });
        box.appendChild(img);
      } else box.appendChild(badge());
      return box;
    }

    async api(action, data = {}) {
      const res = await fetch(this.endpoint, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify(Object.assign({}, data, { pid: this.pid, token: this.token, action })),
      });
      let j;
      try { j = await res.json(); } catch (e) { throw new Error('Unexpected response from the server (HTTP ' + res.status + '). Check the PHP error log or the UserSpice log (type Discord).'); }
      if (!j.ok) throw new Error(j.error || 'Request failed.');
      return j.data || {};
    }

    async upload(action, file, fields = {}) {
      if (file.size > this.meta.max_file_mb * 1048576) throw new Error(file.name + ' is larger than ' + this.meta.max_file_mb + ' MB (Max attachment size in Settings).');
      const php = this.meta.php_upload_limit || 0;
      if (php && file.size > php) throw new Error(file.name + ' (' + fmtBytes(file.size) + ') is larger than this server\'s PHP upload limit of ' + fmtBytes(php) + ' (upload_max_filesize / post_max_size).');
      const fd = new FormData();
      fd.append('pid', this.pid); fd.append('token', this.token); fd.append('action', action);
      for (const [k, v] of Object.entries(fields)) fd.append(k, v);
      fd.append('file', file);
      const res = await fetch(this.endpoint, { method: 'POST', credentials: 'same-origin', body: fd });
      let j;
      if (res.status === 413) throw new Error(file.name + ' (' + fmtBytes(file.size) + ') was refused by the web server as too large (HTTP 413). Raise the request size limit, e.g. nginx client_max_body_size or Apache LimitRequestBody, on this server or its proxy.');
      try { j = await res.json(); } catch (e) { throw new Error('Upload failed (HTTP ' + res.status + ').'); }
      if (!j.ok) throw new Error(j.error || 'Upload failed.');
      return j.data;
    }

    can(flag) { return !!(this.meta && this.meta.scope[flag]); }
    editable(part) { return !!(this.meta && this.meta.scope.editable.includes(part)); }

    toast(msg, type = 'success') {
      const a = h('div', { class: `alert alert-${type} alert-dismissible fade show py-2 small mb-2`, role: 'alert' }, msg,
        h('button', { type: 'button', class: 'btn-close btn-sm', 'aria-label': 'Close', on: { click: () => a.remove() } }));
      this.alerts.prepend(a);
      if (type === 'success') setTimeout(() => a.remove(), 4000);
    }
    fail(e) { this.toast(e && e.message ? e.message : String(e), 'danger'); }

    async busy(btn, fn) {
      if (btn) btn.disabled = true;
      try { return await fn(); } catch (e) { this.fail(e); } finally { if (btn) btn.disabled = false; }
    }

    /* ------------------------------------------------------------ shell */
    async init() {
      try {
        this.meta = await this.api('init');
      } catch (e) {
        clear(this.root).appendChild(h('div', { class: 'alert alert-danger' }, e.message));
        return;
      }
      clear(this.root);
      this.alerts = h('div', { class: 'usd-alerts' });
      const tabs = [];
      const type = this.meta.scope.type;
      if (type === 'events' || type === 'admin') tabs.push(['events', 'Events']);
      if (this.meta.scope.files_tab) tabs.push(['files', 'Files']);
      if (this.meta.scope.logs) tabs.push(['log', 'Delivery log']);
      if (this.meta.scope.admin) tabs.push(['settings', 'Settings']);
      if (this.meta.scope.admin && document.getElementById('usd-docs-tpl')) tabs.push(['docs', 'Documentation']);
      this.body = h('div', { class: 'usd-body pt-3' });
      const nav = h('ul', { class: 'nav nav-tabs' });
      this.tabLinks = {};
      for (const [key, label] of tabs) {
        const a = h('a', { href: '#', class: 'nav-link', text: label, on: { click: (ev) => { ev.preventDefault(); this.show(key); } } });
        this.tabLinks[key] = a;
        nav.appendChild(h('li', { class: 'nav-item' }, a));
      }
      if (tabs.length > 1) this.root.appendChild(nav);
      this.root.append(this.alerts, this.body);
      if (this.meta.scope.admin && !this.meta.connected) {
        this.show('settings');
        this.toast('Connect a Discord bot to get started.', 'info');
      } else {
        this.show(tabs[0][0]);
      }
    }

    show(tab) {
      for (const [k, a] of Object.entries(this.tabLinks)) a.classList.toggle('active', k === tab);
      clear(this.body);
      this.editing = null;
      if (tab === 'events') this.viewEvents();
      else if (tab === 'log') this.viewLog();
      else if (tab === 'files') this.viewFiles();
      else if (tab === 'settings') this.viewSettings();
      else if (tab === 'docs') this.viewDocs();
    }

    /* Server-rendered docs (configure.php puts them in <template> elements). */
    docsFrom(id) {
      const t = document.getElementById(id);
      return t && t.content.childNodes.length ? h('div', { class: 'usd-docs' }, t.content.cloneNode(true)) : null;
    }
    viewDocs() {
      const d = this.docsFrom('usd-docs-tpl');
      this.body.appendChild(d ? h('div', { class: 'card' }, h('div', { class: 'card-body' }, d)) : h('div', { class: 'text-muted small', text: 'No documentation found.' }));
    }

    /* ------------------------------------------------------------ Discord lookups */
    async loadGuilds(refresh = false) {
      if (this.guilds && !refresh) return this.guilds;
      const d = await this.api('guilds', { refresh });
      this.guilds = d.guilds;
      return this.guilds;
    }
    async loadChannels(guild, refresh = false) {
      if (!guild) return [];
      if (this.channels[guild] && !refresh) return this.channels[guild];
      const d = await this.api('channels', { guild_id: guild, refresh });
      this.channels[guild] = d.channels;
      return d.channels;
    }
    async loadEmojis(guild, refresh = false) {
      if (!guild) return [];
      if (this.emojis[guild] && !refresh) return this.emojis[guild];
      const d = await this.api('emojis', { guild_id: guild, refresh });
      this.emojis[guild] = d.emojis;
      return d.emojis;
    }
    channelLabel(guild, channel, dm, dmInfo) {
      if (dm) return '✉ Direct message → ' + (dmInfo ? '@' + (dmInfo.global_name || dmInfo.username) : dm);
      const list = this.channels[guild] || [];
      const c = list.find((x) => x.id === channel);
      const g = (this.guilds || []).find((x) => x.id === guild);
      return (g ? g.name + ' › ' : '') + (c ? '#' + c.name : channel ? '#' + channel : 'no channel');
    }

    /* ============================================================ EVENTS */
    viewEvents() {
      const row = h('div', { class: 'row g-3' });
      this.eventList = h('div', { class: 'list-group usd-event-list' });
      this.eventDetail = h('div', {}, h('div', { class: 'text-muted p-3 border rounded', text: 'Select an event.' }));
      const left = h('div', { class: 'col-lg-4' });
      if (this.can('create_events')) left.appendChild(this.newEventForm());
      left.appendChild(this.eventList);
      row.append(left, h('div', { class: 'col-lg-8' }, this.eventDetail));
      this.body.appendChild(row);
      this.renderEventList();
      if (this.meta.events.length === 1) this.openEvent(this.meta.events[0].name);
    }

    newEventForm() {
      const name = h('input', { class: 'form-control form-control-sm', placeholder: 'new-event-name', maxlength: 100, pattern: '[a-z0-9][a-z0-9._\\-]*' });
      const btn = h('button', { class: 'btn btn-sm btn-primary', type: 'submit', text: 'Add event' });
      return h('form', { class: 'input-group mb-2', on: { submit: (ev) => { ev.preventDefault(); this.busy(btn, async () => {
        const d = await this.api('event_create', { name: name.value.trim().toLowerCase() });
        name.value = '';
        await this.refreshEvents();
        this.openEvent(d.event.name);
      }); } } }, name, btn);
    }

    async refreshEvents() {
      const d = await this.api('init');
      this.meta.events = d.events;
      this.meta.event_names = d.event_names;
      this.renderEventList();
    }

    renderEventList() {
      clear(this.eventList);
      if (!this.meta.events.length) {
        this.eventList.appendChild(h('div', { class: 'list-group-item text-muted small' },
          'No events yet. Call ', h('code', { text: "usDiscord('my-event', $data)" }), ' anywhere in your code and it shows up here.'));
        return;
      }
      for (const e of this.meta.events) {
        const badge = e.status === 'discovered' ? h('span', { class: 'badge text-bg-warning', text: 'new' })
          : e.status === 'disabled' ? h('span', { class: 'badge text-bg-secondary', text: 'off' })
          : h('span', { class: 'badge text-bg-light border', text: e.active_rules + '/' + e.rule_count + ' rules' });
        const a = h('a', { href: '#', class: 'list-group-item list-group-item-action d-flex justify-content-between align-items-center' + (this.event && this.event.name === e.name ? ' active' : ''),
          on: { click: (ev) => { ev.preventDefault(); this.openEvent(e.name); } } },
          h('span', { class: 'text-truncate' }, h('code', { class: 'usd-ev-name', text: e.name }),
            e.description ? h('div', { class: 'small text-muted text-truncate', text: e.description }) : null), badge);
        this.eventList.appendChild(a);
      }
    }

    async openEvent(name) {
      try {
        const d = await this.api('event_get', { name });
        this.event = d.event;
        this.editing = null;
        this.renderEventList();
        this.renderEvent();
        if (this.meta.connected) this.loadGuilds().then(() => this.prefetchChannels()).catch(() => {});
      } catch (e) { this.fail(e); }
    }

    async prefetchChannels() {
      const gs = new Set((this.event ? this.event.rules : []).map((r) => r.guild_id).filter(Boolean));
      for (const g of gs) { try { await this.loadChannels(g); } catch (e) { /* shown when editing */ } }
      if (this.event && !this.editing) this.renderRules();
    }

    renderEvent() {
      const e = this.event;
      clear(this.eventDetail);
      const card = h('div', { class: 'card' });
      const head = h('div', { class: 'card-header d-flex flex-wrap gap-2 align-items-center' },
        h('code', { class: 'fs-6 me-auto', text: e.name }),
        e.defined_in_code ? h('span', { class: 'badge text-bg-info', title: 'Declared with UsDiscord::defineEvent()', text: 'defined in code' }) : null,
        h('span', { class: 'small text-muted', text: e.trigger_count + ' calls' + (e.last_triggered_at ? ' · last ' + e.last_triggered_at : '') }));
      const body = h('div', { class: 'card-body' });

      if (e.status === 'discovered') {
        body.appendChild(h('div', { class: 'alert alert-warning py-2 small' },
          h('strong', { text: 'New event. ' }), 'It was called but has not been set up, so nothing is sent yet. ',
          'Add a rule below, then activate the event.',
          this.editable('enabled') ? h('button', { class: 'btn btn-sm btn-warning ms-2', text: 'Activate event', on: { click: (ev) => this.saveEvent(ev.target, { status: 'active' }) } }) : null));
      }

      // Description + status
      if (this.editable('event') || this.editable('enabled')) {
        const desc = h('input', { class: 'form-control form-control-sm', value: e.description || '', maxlength: 255, placeholder: 'What is this event for?', disabled: !this.editable('event') });
        const status = h('select', { class: 'form-select form-select-sm', disabled: !this.editable('enabled') || e.status === 'discovered' },
          h('option', { value: 'active', text: 'Active', selected: e.status === 'active' }),
          h('option', { value: 'disabled', text: 'Disabled', selected: e.status === 'disabled' }),
          e.status === 'discovered' ? h('option', { value: 'discovered', text: 'Not set up', selected: true }) : null);
        const save = h('button', { class: 'btn btn-sm btn-outline-primary', text: 'Save' });
        save.addEventListener('click', () => {
          const p = {};
          if (this.editable('event')) p.description = desc.value;
          if (this.editable('enabled') && status.value !== 'discovered') p.status = status.value;
          this.saveEvent(save, p);
        });
        body.appendChild(h('div', { class: 'row g-2 mb-3 align-items-end' },
          h('div', { class: 'col-md-7' }, h('label', { class: 'form-label small mb-1', text: 'Description' }), desc),
          h('div', { class: 'col-md-3' }, h('label', { class: 'form-label small mb-1', text: 'Status' }), status),
          h('div', { class: 'col-md-2 d-grid' }, save)));
      } else if (e.description) {
        body.appendChild(h('p', { class: 'text-muted', text: e.description }));
      }

      body.appendChild(this.variablesBlock());
      this.rulesBox = h('div', { class: 'mt-3' });
      body.appendChild(this.rulesBox);
      card.append(head, body);
      if (this.can('delete_events')) {
        card.appendChild(h('div', { class: 'card-footer text-end' }, h('button', { class: 'btn btn-sm btn-outline-danger', text: 'Delete event',
          on: { click: (ev) => {
            if (!confirm(`Delete "${e.name}" and all its rules? Calls to it will show up as a new event again.`)) return;
            this.busy(ev.target, async () => { await this.api('event_delete', { name: e.name }); this.event = null; await this.refreshEvents();
              clear(this.eventDetail).appendChild(h('div', { class: 'text-muted p-3 border rounded', text: 'Event deleted.' })); });
          } } })));
      }
      this.eventDetail.appendChild(card);
      this.renderRules();
    }

    async saveEvent(btn, p) {
      await this.busy(btn, async () => {
        const d = await this.api('event_save', Object.assign({ name: this.event.name }, p));
        this.event = d.event;
        await this.refreshEvents();
        this.renderEvent();
        this.toast('Event saved.');
      });
    }

    variablesBlock() {
      const e = this.event;
      const wrap = h('details', { class: 'usd-vars border rounded p-2' });
      wrap.appendChild(h('summary', { class: 'small fw-semibold' }, 'Variables ', h('span', { class: 'text-muted fw-normal', text: '(click to insert into the field you were editing)' })));
      const list = h('div', { class: 'd-flex flex-wrap gap-1 mt-2' });
      for (const v of e.variable_list) {
        const title = (v.label ? v.label + ' — ' : '') + (v.example !== '' ? 'e.g. ' + v.example : '');
        list.appendChild(h('button', { type: 'button', class: 'btn btn-sm ' + (v.builtin ? 'btn-outline-secondary' : 'btn-outline-primary') + ' usd-var', title: title || null,
          text: '${' + v.path + '}', on: { mousedown: (ev) => ev.preventDefault(), click: () => this.insert('${' + v.path + '}') } }));
      }
      wrap.appendChild(list);
      if (!e.sample) {
        wrap.appendChild(h('div', { class: 'small text-muted mt-2', text: 'No sample yet. Once the event is called, the variables in its $data show up here.' }));
      } else {
        wrap.appendChild(h('details', { class: 'mt-2' }, h('summary', { class: 'small', text: 'Last sample $data' }),
          h('pre', { class: 'usd-pre small mt-1', text: JSON.stringify(e.sample, null, 2) })));
      }
      return wrap;
    }

    /** Inserts text at the cursor of the last focused template field. */
    insert(text, field) {
      const el = field || this.lastField;
      if (!el || !document.body.contains(el)) {
        if (navigator.clipboard) navigator.clipboard.writeText(text).catch(() => {});
        this.toast('Copied ' + text + '. Click into a message field first to insert it there.', 'info');
        return;
      }
      const s = el.selectionStart ?? el.value.length, e = el.selectionEnd ?? el.value.length;
      el.value = el.value.slice(0, s) + text + el.value.slice(e);
      el.focus();
      el.selectionStart = el.selectionEnd = s + text.length;
      el.dispatchEvent(new Event('input', { bubbles: true }));
    }

    /* ------------------------------------------------------------ rules list */
    renderRules() {
      if (!this.rulesBox) return;
      clear(this.rulesBox);
      if (this.editing) return;
      const e = this.event;
      this.rulesBox.appendChild(h('div', { class: 'd-flex align-items-center mb-2' },
        h('h6', { class: 'mb-0 me-auto', text: 'Rules' }),
        this.can('create_rules') ? h('button', { class: 'btn btn-sm btn-success', text: '+ Add rule', on: { click: (ev) => this.busy(ev.target, async () => {
          const d = await this.api('rule_create', { event: e.name });
          e.rules.push(d.rule);
          this.editRule(d.rule);
        }) } }) : null));
      if (!e.rules.length) {
        this.rulesBox.appendChild(h('div', { class: 'text-muted small border rounded p-3', text: 'No rules yet. A rule picks a channel and the message to post there.' }));
        return;
      }
      for (const r of e.rules) {
        const nf = r.filters.conditions.length;
        const parts = [];
        if (r.message.content) parts.push('text');
        if (r.message.embeds.length) parts.push(r.message.embeds.length + ' embed' + (r.message.embeds.length > 1 ? 's' : ''));
        if (r.message.poll) parts.push('poll');
        if (r.message.files.length) parts.push(r.message.files.length + ' file' + (r.message.files.length > 1 ? 's' : ''));
        this.rulesBox.appendChild(h('div', { class: 'usd-rule border rounded p-2 mb-2 d-flex flex-wrap gap-2 align-items-center' },
          h('span', { class: 'badge ' + (r.enabled ? 'text-bg-success' : 'text-bg-secondary'), text: r.enabled ? 'on' : 'off' }),
          h('div', { class: 'me-auto' },
            h('div', { class: 'fw-semibold', text: r.name || 'Rule #' + r.id }),
            h('div', { class: 'small text-muted', text: this.channelLabel(r.guild_id, r.channel_id, r.dm_user, r.dm_user_info) + ' · ' + (nf ? nf + ' filter' + (nf > 1 ? 's' : '') : 'always') + (parts.length ? ' · ' + parts.join(', ') : ' · empty message') })),
          h('button', { class: 'btn btn-sm btn-outline-primary', text: 'Edit', on: { click: () => this.editRule(r) } }),
          this.can('test') ? h('button', { class: 'btn btn-sm btn-outline-secondary', text: 'Send test', title: 'Send now with the last sample data (filters ignored)',
            on: { click: (ev) => this.testRule(ev.target, r.id) } }) : null,
          this.can('delete_rules') ? h('button', { class: 'btn btn-sm btn-outline-danger', text: 'Delete', on: { click: (ev) => {
            if (!confirm('Delete this rule?')) return;
            this.busy(ev.target, async () => { await this.api('rule_delete', { id: r.id }); e.rules = e.rules.filter((x) => x.id !== r.id); this.renderRules(); this.refreshEvents(); });
          } } }) : null));
      }
    }

    async testRule(btn, id) {
      await this.busy(btn, async () => {
        const d = await this.api('rule_test', { id });
        if (d.ok) this.toast('Test message sent.');
        else this.toast('Test failed: ' + (d.error || d.status), 'danger');
      });
    }

    /* ============================================================ RULE EDITOR */
    editRule(rule) {
      this.editing = clone(rule);
      const r = this.editing;
      this.rememberFiles(Object.values(r.files.refs || {}));
      clear(this.rulesBox);
      const ed = h('div', { class: 'usd-editor border rounded p-3' });
      ed.addEventListener('focusin', (ev) => { if (ev.target.matches('[data-tpl]')) this.lastField = ev.target; });
      this.preview = h('div', { class: 'usd-preview-wrap' });

      ed.appendChild(h('div', { class: 'd-flex align-items-center mb-3' },
        h('h6', { class: 'mb-0 me-auto', text: 'Edit rule' + (r.key ? ' (' + r.key + ')' : '') }),
        h('button', { class: 'btn-close', 'aria-label': 'Close', on: { click: () => this.closeEditor() } })));

      // Basics
      const basics = h('div', { class: 'row g-2 mb-3' });
      basics.appendChild(h('div', { class: 'col-md-8' }, h('label', { class: 'form-label small mb-1', text: 'Rule name' }),
        h('input', { class: 'form-control form-control-sm', value: r.name, maxlength: 100, disabled: !this.editable('name'), on: { input: (ev) => { r.name = ev.target.value; } } })));
      basics.appendChild(h('div', { class: 'col-md-4 d-flex align-items-end' }, h('div', { class: 'form-check form-switch' },
        h('input', { class: 'form-check-input', type: 'checkbox', id: 'usd-en-' + r.id, checked: r.enabled, disabled: !this.editable('enabled'), on: { change: (ev) => { r.enabled = ev.target.checked; } } }),
        h('label', { class: 'form-check-label', for: 'usd-en-' + r.id, text: 'Enabled' }))));
      ed.appendChild(basics);

      ed.appendChild(this.sectionDestination(r));
      ed.appendChild(this.sectionFilters(r));
      ed.appendChild(this.sectionContent(r));
      ed.appendChild(this.sectionEmbeds(r));
      ed.appendChild(this.sectionPoll(r));
      ed.appendChild(this.sectionFiles(r));
      ed.appendChild(this.sectionOptions(r));

      const save = h('button', { class: 'btn btn-primary btn-sm', text: 'Save rule' });
      save.addEventListener('click', () => this.saveRule(save));
      const prev = h('button', { class: 'btn btn-outline-secondary btn-sm', text: 'Preview' });
      prev.addEventListener('click', () => this.previewRule(prev));
      ed.appendChild(h('div', { class: 'd-flex flex-wrap gap-2 mt-3 pt-3 border-top' }, save, prev,
        this.can('test') ? h('button', { class: 'btn btn-outline-secondary btn-sm', text: 'Save & send test', on: { click: async (ev) => {
          if (await this.saveRule(ev.target, true)) this.testRule(ev.target, r.id);
        } } }) : null,
        h('button', { class: 'btn btn-link btn-sm ms-auto', text: 'Cancel', on: { click: () => this.closeEditor() } })));
      ed.appendChild(this.preview);
      this.rulesBox.appendChild(ed);
      ed.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    closeEditor() { this.editing = null; this.renderRules(); }

    payloadOf(r) {
      return { name: r.name, enabled: r.enabled, guild_id: r.guild_id, channel_id: r.channel_id, dm_user: r.dm_user || '', filters: r.filters, message: r.message };
    }

    async saveRule(btn, quiet = false) {
      const r = this.editing;
      let ok = false;
      await this.busy(btn, async () => {
        const d = await this.api('rule_save', { id: r.id, rule: this.payloadOf(r) });
        const i = this.event.rules.findIndex((x) => x.id === r.id);
        if (i >= 0) this.event.rules[i] = d.rule;
        // Keep the editor's own objects: its inputs are bound to r.message / r.filters, so replacing them with the
        // server's copy would detach the inputs and later edits would silently not be saved. Take only what the
        // server works out (file info, timestamps, DM user info).
        r.files = clone(d.rule.files);
        r.updated_at = d.rule.updated_at;
        r.dm_user_info = d.rule.dm_user_info;
        this.rememberFiles(Object.values(d.rule.files.refs || {}));
        ok = true;
        if (!quiet) this.toast('Rule saved.');
        this.refreshEvents();
      });
      return ok;
    }

    async previewRule(btn) {
      await this.busy(btn, async () => {
        const d = await this.api('rule_preview', { id: this.editing.id, rule: this.payloadOf(this.editing) });
        this.renderPreview(this.preview, d);
      });
    }

    section(title, help, ...kids) {
      return h('fieldset', { class: 'usd-section mb-3' },
        h('legend', { class: 'usd-legend' }, title, help ? h('span', { class: 'text-muted small fw-normal ms-2', text: help }) : null), ...kids);
    }

    /* ---- destination: a server channel, or a direct message to a Discord user */
    sectionDestination(r) {
      const ro = !this.editable('channel');
      const dmAllowed = this.can('dm');
      let mode = r.dm_user ? 'dm' : 'channel';
      const gSel = h('select', { class: 'form-select form-select-sm', disabled: ro });
      const cSel = h('select', { class: 'form-select form-select-sm', disabled: ro });
      const fillChannels = async (refresh = false) => {
        clear(cSel).appendChild(h('option', { value: '', text: r.guild_id ? 'Loading…' : '— pick a server first —' }));
        if (!r.guild_id) return;
        try {
          const list = await this.loadChannels(r.guild_id, refresh);
          clear(cSel).appendChild(h('option', { value: '', text: '— channel —' }));
          let cat = null, group = cSel;
          for (const c of list) {
            if (c.category !== cat) { cat = c.category; group = cat ? h('optgroup', { label: cat }) : cSel; if (cat) cSel.appendChild(group); }
            group.appendChild(h('option', { value: c.id, text: '#' + c.name + (c.type === 5 ? ' (announcement)' : ''), selected: c.id === r.channel_id }));
          }
        } catch (e) { clear(cSel).appendChild(h('option', { value: '', text: 'Could not load channels' })); this.fail(e); }
      };
      const fillGuilds = async (refresh = false) => {
        clear(gSel).appendChild(h('option', { value: '', text: 'Loading…' }));
        try {
          const gs = await this.loadGuilds(refresh);
          clear(gSel).appendChild(h('option', { value: '', text: gs.length ? (mode === 'dm' ? '— none —' : '— server —') : 'The bot is not in any server' }));
          for (const g of gs) gSel.appendChild(h('option', { value: g.id, text: g.name, selected: g.id === r.guild_id }));
          await fillChannels(refresh);
        } catch (e) { clear(gSel).appendChild(h('option', { value: '', text: 'Could not load servers' })); this.fail(e); }
      };
      gSel.addEventListener('change', () => { r.guild_id = gSel.value; r.channel_id = ''; fillChannels(); });
      cSel.addEventListener('change', () => { r.channel_id = cSel.value; });
      if (this.meta.connected) fillGuilds();
      else clear(gSel).appendChild(h('option', { text: 'No bot connected' }));

      // Direct message recipient
      const dmIn = h('input', { class: 'form-control form-control-sm font-monospace', value: r.dm_user || '', maxlength: 150, disabled: ro || !dmAllowed,
        placeholder: this.can('admin') ? 'Discord user id, e.g. 123456789012345678, or ${discord_id}' : 'Discord user id, e.g. 123456789012345678',
        on: { input: (ev) => { r.dm_user = ev.target.value.trim(); who.textContent = ''; } } });
      const who = h('div', { class: 'small mt-1' });
      const showUser = (u, shared = true) => {
        clear(who);
        who.appendChild(h('div', { class: 'd-flex align-items-center gap-2' },
          u.avatar ? h('img', { src: u.avatar, class: 'usd-avatar', alt: '' }) : h('span', { class: 'usd-avatar usd-avatar-ph' }),
          h('span', {}, h('strong', { text: u.global_name || u.username }), ' ', h('span', { class: 'text-muted', text: '@' + u.username }), u.bot ? h('span', { class: 'usd-bot-tag ms-1', text: 'BOT' }) : null)));
        if (!shared) return;
        if (u.bot) who.appendChild(h('div', { class: 'text-danger', text: 'This is a bot account. Bots can\'t receive direct messages from other bots.' }));
        else if (u.shared_guilds === null) who.appendChild(h('div', { class: 'text-muted', text: 'Couldn\'t check which servers you share. Discord only delivers the DM if the user shares a server with the bot.' }));
        else if (!u.shared_guilds.length) who.appendChild(h('div', { class: 'text-danger', text: '⚠ This user shares no server with the bot, so Discord will refuse the DM. Invite them to one of the bot\'s servers first.' }));
        else who.appendChild(h('div', { class: 'text-success', text: '✓ Shares ' + u.shared_guilds.join(', ') + ' with the bot. The user must allow direct messages from members of that server (its Privacy Settings).' }));
      };
      const check = h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', text: 'Check user', disabled: ro || !dmAllowed,
        on: { click: (ev) => this.busy(ev.target, async () => {
          if (!/^\d{5,20}$/.test(r.dm_user || '')) throw new Error(r.dm_user && r.dm_user.includes('${') ? 'A ${variable} is filled in when the event fires, so it can\'t be checked now.' : 'Enter a Discord user id (Discord Developer Mode → right-click the user → Copy User ID).');
          showUser((await this.api('dm_user', { user_id: r.dm_user, refresh: true })).user);
        }) } });
      if (r.dm_user_info) showUser(r.dm_user_info, false);   // from cache; "Check user" also checks shared servers

      const refresh = h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', text: '↻ Refresh', title: 'Reload servers and channels from Discord',
        disabled: ro, on: { click: () => fillGuilds(true) } });
      const chanRow = h('div', { class: 'row g-2' }, h('div', { class: 'col-md-5' }, gSel), h('div', { class: 'col-md-5' }, cSel), h('div', { class: 'col-md-2 d-grid' }, refresh));
      const emojiBox = h('div', { class: 'col-md-5' });
      const dmRow = h('div', {},
        h('div', { class: 'input-group input-group-sm' }, h('span', { class: 'input-group-text', text: 'To user' }), dmIn, check), who,
        h('div', { class: 'row g-2 mt-1 align-items-center' }, emojiBox,
          h('div', { class: 'col-md-7 form-text mt-0', text: 'Server for the custom emoji picker (optional). Discord delivers a bot\'s DM only to users who share a server with it and allow DMs from its members.' })));

      // Switching keeps what was typed/selected; only the visible mode is saved (payloadOf reads r).
      const apply = () => {
        const dm = mode === 'dm';
        chanRow.hidden = dm; dmRow.hidden = !dm;
        (dm ? emojiBox : chanRow.firstChild).appendChild(gSel);   // one server select, moved between the layouts
        r.dm_user = dm ? dmIn.value.trim() : '';
        r.channel_id = dm ? '' : (cSel.value || r.channel_id);
      };
      const radio = (val, label) => {
        const id = 'usd-dest-' + val + '-' + this.pid + '-' + r.id;
        return h('div', { class: 'form-check form-check-inline' },
          h('input', { class: 'form-check-input', type: 'radio', name: 'usd-dest-' + this.pid + '-' + r.id, id, value: val, checked: mode === val,
            disabled: ro || (val === 'dm' && !dmAllowed && mode !== 'dm'), on: { change: () => { mode = val; apply(); } } }),
          h('label', { class: 'form-check-label small', for: id, text: label }));
      };
      const modes = (dmAllowed || mode === 'dm') ? h('div', { class: 'mb-2' }, radio('channel', 'Server channel'), radio('dm', 'Direct message')) : null;
      apply();
      return this.section('Destination', mode === 'dm' || dmAllowed ? 'a server channel, or a direct message to a user' : 'server and channel', modes, chanRow, dmRow);
    }

    /* ---- filters */
    sectionFilters(r) {
      const box = h('div');
      const dl = h('datalist', { id: 'usd-vars-' + this.pid });
      for (const v of this.event.variable_list) dl.appendChild(h('option', { value: v.path }));
      const ro = !this.editable('filters');
      const render = () => {
        clear(box);
        const match = h('select', { class: 'form-select form-select-sm d-inline-block w-auto mx-1', disabled: ro },
          h('option', { value: 'all', text: 'all', selected: r.filters.match === 'all' }), h('option', { value: 'any', text: 'any', selected: r.filters.match === 'any' }));
        match.addEventListener('change', () => { r.filters.match = match.value; });
        box.appendChild(h('div', { class: 'small mb-2' }, 'Send only when ', match, ' of these match',
          h('span', { class: 'text-muted', text: ' (no conditions = always send)' })));
        r.filters.conditions.forEach((c, i) => {
          const needsValue = !['exists', 'not_exists', 'empty', 'not_empty'].includes(c.op);
          const op = h('select', { class: 'form-select form-select-sm', disabled: ro });
          for (const [k, label] of Object.entries(this.meta.operators)) op.appendChild(h('option', { value: k, text: label, selected: k === c.op }));
          op.addEventListener('change', () => { c.op = op.value; render(); });
          box.appendChild(h('div', { class: 'row g-1 mb-1 align-items-center' },
            h('div', { class: 'col-md-4' }, h('input', { class: 'form-control form-control-sm font-monospace', list: dl.id, placeholder: 'variable.path', value: c.path, disabled: ro, on: { input: (ev) => { c.path = ev.target.value.trim(); } } })),
            h('div', { class: 'col-md-3' }, op),
            h('div', { class: 'col-md-3' }, needsValue ? h('input', { class: 'form-control form-control-sm', placeholder: 'value', value: c.value, disabled: ro, on: { input: (ev) => { c.value = ev.target.value; } } }) : null),
            h('div', { class: 'col-md-1' }, needsValue ? h('div', { class: 'form-check', title: 'Case-sensitive' },
              h('input', { class: 'form-check-input', type: 'checkbox', checked: c.case, disabled: ro, on: { change: (ev) => { c.case = ev.target.checked; } } }),
              h('label', { class: 'form-check-label small', text: 'Aa' })) : null),
            h('div', { class: 'col-md-1 text-end' }, ro ? null : h('button', { type: 'button', class: 'btn btn-sm btn-outline-danger', text: '×', title: 'Remove', on: { click: () => { r.filters.conditions.splice(i, 1); render(); } } }))));
        });
        if (!ro && r.filters.conditions.length < 25) {
          box.appendChild(h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary mt-1', text: '+ Condition',
            on: { click: () => { r.filters.conditions.push({ path: '', op: 'equals', value: '', case: false }); render(); } } }));
        }
      };
      render();
      return this.section('Filters', 'e.g. action equals closed', dl, box);
    }

    /* ---- text */
    toolbar(r, field) {
      const varSel = h('select', { class: 'form-select form-select-sm w-auto', title: 'Insert variable' }, h('option', { value: '', text: '${ } Variable…' }));
      for (const v of this.event.variable_list) varSel.appendChild(h('option', { value: v.path, text: v.path + (v.label ? ' — ' + v.label : '') }));
      varSel.addEventListener('change', () => { if (varSel.value) this.insert('${' + varSel.value + '}', field); varSel.value = ''; });
      const emoBtn = h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', text: '😀 Emoji' });
      emoBtn.addEventListener('click', () => this.emojiPicker(emoBtn, r, (code) => this.insert(code, field)));
      return h('div', { class: 'd-flex flex-wrap gap-1 mb-1' }, varSel, emoBtn);
    }

    tplInput(value, onInput, opts = {}) {
      const el = h(opts.multiline ? 'textarea' : 'input', { class: 'form-control form-control-sm', dataset: { tpl: '1' }, value: value || '',
        rows: opts.rows || null, placeholder: opts.placeholder || null, maxlength: opts.max || null, disabled: !!opts.disabled });
      el.addEventListener('input', () => onInput(el.value));
      return el;
    }

    sectionContent(r) {
      const ro = !this.editable('content');
      const counter = h('span', { class: 'small text-muted' });
      const ta = this.tplInput(r.message.content, (v) => { r.message.content = v; count(); }, { multiline: true, rows: 4, max: 4000, disabled: ro,
        placeholder: 'e.g. 🚀 **${repository.name}** released ${release.tag_name} — ${release.html_url}' });
      const count = () => { counter.textContent = ta.value.length + ' / 2000 (before variables are filled in)'; };
      count();
      return this.section('Message text', 'markdown, links, mentions, emojis', ro ? null : this.toolbar(r, ta), ta, counter);
    }

    /* ---- embeds */
    sectionEmbeds(r) {
      const ro = !this.editable('embeds');
      const box = h('div');
      const render = () => {
        clear(box);
        r.message.embeds.forEach((e, i) => box.appendChild(this.embedCard(r, e, i, ro, render)));
        if (!ro && r.message.embeds.length < 10) {
          box.appendChild(h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', text: '+ Embed', on: { click: () => {
            r.message.embeds.push({ title: '', url: '', description: '', color: '#5865F2', author_name: '', author_url: '', author_icon: '', thumbnail: '', image: '', footer_text: '', footer_icon: '', timestamp: '', fields: [] });
            render();
          } } }));
        }
      };
      render();
      return this.section('Embeds', 'rich cards (up to 10)', box);
    }

    embedCard(r, e, i, ro, rerender) {
      const f = (key, label, opts = {}) => h('div', { class: opts.col || 'col-md-6' }, h('label', { class: 'form-label small mb-0', text: label }),
        this.tplInput(e[key], (v) => { e[key] = v; }, Object.assign({ disabled: ro }, opts)));
      // Image field: a URL, or a library image picked with the button (stored as file:key).
      const img = (key, label, col = 'col-md-6') => {
        const prev = h('span', { class: 'usd-field-thumb' });
        const showPrev = () => {
          clear(prev);
          const m = /^file:([a-z0-9_-]+)$/.exec((e[key] || '').trim());
          const info = m ? this.fileInfo[m[1]] : null;
          if (info) prev.appendChild(this.thumb(info, 'usd-mini-thumb'));
        };
        const input = this.tplInput(e[key], (v) => { e[key] = v; showPrev(); }, { disabled: ro, placeholder: 'https://…, or pick from the library' });
        const lib = this.meta.scope.library !== false && !ro
          ? h('button', { type: 'button', class: 'btn btn-outline-secondary', title: 'Pick an image from the file library', text: '📁' }) : null;
        if (lib) lib.addEventListener('click', () => this.filePicker(lib, { images: true }, (fl) => {
          input.value = 'file:' + fl.key; e[key] = input.value; showPrev();
        }));
        showPrev();
        return h('div', { class: col }, h('label', { class: 'form-label small mb-0', text: label }),
          h('div', { class: 'input-group input-group-sm' }, input, prev, lib));
      };
      const color = h('input', { type: 'color', class: 'form-control form-control-sm form-control-color', value: /^#[0-9a-fA-F]{6}$/.test(e.color) ? e.color : '#5865F2', disabled: ro });
      const noColor = h('input', { type: 'checkbox', class: 'form-check-input', checked: !e.color, disabled: ro });
      color.addEventListener('input', () => { e.color = color.value; noColor.checked = false; card.style.borderLeftColor = color.value; });
      noColor.addEventListener('change', () => { e.color = noColor.checked ? '' : color.value; });
      const tsSel = h('select', { class: 'form-select form-select-sm', disabled: ro },
        h('option', { value: '', text: 'No timestamp', selected: e.timestamp === '' }),
        h('option', { value: 'now', text: 'Time of sending', selected: e.timestamp === 'now' }),
        h('option', { value: 'custom', text: 'From a variable…', selected: e.timestamp !== '' && e.timestamp !== 'now' }));
      const tsIn = this.tplInput(e.timestamp !== 'now' ? e.timestamp : '', (v) => { e.timestamp = v; }, { placeholder: '${release.published_at}', disabled: ro });
      tsIn.classList.toggle('d-none', tsSel.value !== 'custom');
      tsSel.addEventListener('change', () => { tsIn.classList.toggle('d-none', tsSel.value !== 'custom'); e.timestamp = tsSel.value === 'custom' ? tsIn.value : tsSel.value; });

      const fieldsBox = h('div');
      const renderFields = () => {
        clear(fieldsBox);
        e.fields.forEach((fl, j) => fieldsBox.appendChild(h('div', { class: 'row g-1 mb-1 align-items-center' },
          h('div', { class: 'col-md-4' }, this.tplInput(fl.name, (v) => { fl.name = v; }, { placeholder: 'Field name', disabled: ro })),
          h('div', { class: 'col-md-5' }, this.tplInput(fl.value, (v) => { fl.value = v; }, { placeholder: 'Field value', disabled: ro })),
          h('div', { class: 'col-md-2' }, h('div', { class: 'form-check' }, h('input', { class: 'form-check-input', type: 'checkbox', checked: fl.inline, disabled: ro, on: { change: (ev) => { fl.inline = ev.target.checked; } } }),
            h('label', { class: 'form-check-label small', text: 'inline' }))),
          h('div', { class: 'col-md-1 text-end' }, ro ? null : h('button', { type: 'button', class: 'btn btn-sm btn-outline-danger', text: '×', on: { click: () => { e.fields.splice(j, 1); renderFields(); } } })))));
        if (!ro && e.fields.length < 25) fieldsBox.appendChild(h('button', { type: 'button', class: 'btn btn-sm btn-link px-0', text: '+ Field', on: { click: () => { e.fields.push({ name: '', value: '', inline: false }); renderFields(); } } }));
      };
      renderFields();

      const desc = this.tplInput(e.description, (v) => { e.description = v; }, { multiline: true, rows: 3, disabled: ro, placeholder: 'Description (markdown)' });
      const card = h('div', { class: 'usd-embed-card border rounded p-2 mb-2' },
        h('div', { class: 'd-flex align-items-center gap-2 mb-2' }, h('strong', { class: 'small me-auto', text: 'Embed ' + (i + 1) }),
          h('label', { class: 'small', text: 'Color' }), color,
          h('div', { class: 'form-check small mb-0' }, noColor, h('label', { class: 'form-check-label', text: 'none' })),
          ro ? null : h('button', { type: 'button', class: 'btn btn-sm btn-outline-danger', text: 'Remove', on: { click: () => { r.message.embeds.splice(i, 1); rerender(); } } })),
        h('div', { class: 'row g-2' },
          f('title', 'Title'), f('url', 'Title link (URL)', { placeholder: 'https://… or ${html_url}' }),
          h('div', { class: 'col-12' }, h('label', { class: 'form-label small mb-0', text: 'Description' }), ro ? null : this.toolbar(r, desc), desc),
          f('author_name', 'Author', { col: 'col-md-4' }), f('author_url', 'Author link', { col: 'col-md-4' }), img('author_icon', 'Author icon', 'col-md-4'),
          img('thumbnail', 'Thumbnail'), img('image', 'Image'),
          f('footer_text', 'Footer'), img('footer_icon', 'Footer icon'),
          h('div', { class: 'col-md-6' }, h('label', { class: 'form-label small mb-0', text: 'Timestamp' }), tsSel, tsIn),
          h('div', { class: 'col-12' }, h('label', { class: 'form-label small mb-0', text: 'Fields' }), fieldsBox)));
      if (e.color) card.style.borderLeftColor = e.color;
      return card;
    }

    /* ---- poll */
    sectionPoll(r) {
      const ro = !this.editable('poll');
      const box = h('div');
      const on = h('input', { class: 'form-check-input', type: 'checkbox', checked: !!r.message.poll, disabled: ro });
      const render = () => {
        clear(box);
        const p = r.message.poll;
        if (!p) return;
        box.appendChild(h('div', { class: 'mb-2' }, h('label', { class: 'form-label small mb-0', text: 'Question' }),
          this.tplInput(p.question, (v) => { p.question = v; }, { max: 600, disabled: ro, placeholder: 'Which release should we ship first?' })));
        p.answers.forEach((a, i) => {
          const emo = h('input', { class: 'form-control form-control-sm usd-emo-in', value: a.emoji, placeholder: '🙂', disabled: ro, on: { input: (ev) => { a.emoji = ev.target.value; } } });
          const pick = h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', text: '😀', disabled: ro });
          pick.addEventListener('click', () => this.emojiPicker(pick, r, (code) => { emo.value = code; a.emoji = code; }));
          box.appendChild(h('div', { class: 'input-group input-group-sm mb-1' },
            h('span', { class: 'input-group-text', text: String(i + 1) }), emo, pick,
            this.tplInput(a.text, (v) => { a.text = v; }, { placeholder: 'Answer (max 55 characters)', disabled: ro }),
            ro ? null : h('button', { type: 'button', class: 'btn btn-outline-danger', text: '×', on: { click: () => { p.answers.splice(i, 1); render(); } } })));
        });
        if (!ro && p.answers.length < 10) box.appendChild(h('button', { type: 'button', class: 'btn btn-sm btn-link px-0', text: '+ Answer', on: { click: () => { p.answers.push({ text: '', emoji: '' }); render(); } } }));
        const dur = h('select', { class: 'form-select form-select-sm w-auto', disabled: ro });
        for (const [hrs, label] of [[1, '1 hour'], [4, '4 hours'], [8, '8 hours'], [24, '24 hours'], [72, '3 days'], [168, '1 week'], [336, '2 weeks'], [768, '32 days']]) {
          dur.appendChild(h('option', { value: hrs, text: label, selected: p.duration === hrs }));
        }
        if (![1, 4, 8, 24, 72, 168, 336, 768].includes(p.duration)) dur.appendChild(h('option', { value: p.duration, text: p.duration + ' hours', selected: true }));
        dur.addEventListener('change', () => { p.duration = parseInt(dur.value, 10); });
        box.appendChild(h('div', { class: 'd-flex flex-wrap gap-3 align-items-center mt-2' },
          h('label', { class: 'small', text: 'Duration' }), dur,
          h('div', { class: 'form-check mb-0' }, h('input', { class: 'form-check-input', type: 'checkbox', checked: p.multiselect, disabled: ro, on: { change: (ev) => { p.multiselect = ev.target.checked; } } }),
            h('label', { class: 'form-check-label small', text: 'Allow multiple answers' }))));
      };
      on.addEventListener('change', () => {
        r.message.poll = on.checked ? { question: '', answers: [{ text: '', emoji: '' }, { text: '', emoji: '' }], duration: 24, multiselect: false } : null;
        render();
      });
      render();
      return this.section('Poll', null, h('div', { class: 'form-check form-switch mb-2' }, on, h('label', { class: 'form-check-label small', text: 'Attach a poll' })), box);
    }

    /* ---- files */
    sectionFiles(r) {
      const ro = !this.editable('files');
      const box = h('div');
      const add = (fl) => {
        this.rememberFiles([fl]);
        if (r.message.files.includes(fl.key)) return;
        if (r.message.files.length >= 10) { this.toast('A message can carry at most 10 files.', 'warning'); return; }
        r.message.files.push(fl.key);
      };
      const render = () => {
        clear(box);
        if (!r.message.files.length) box.appendChild(h('div', { class: 'small text-muted mb-1', text: 'No files attached. Files passed to usDiscord(..., [\'files\' => ...]) are added at send time.' }));
        r.message.files.forEach((key, i) => {
          const fl = this.fileInfo[key] || { key, filename: key };
          box.appendChild(h('div', { class: 'd-flex align-items-center gap-2 small mb-1 usd-attach-row' },
            this.thumb(fl, 'usd-mini-thumb'), h('code', { text: key }),
            h('span', { class: 'text-muted text-truncate', text: (fl.filename || '') + (fl.size ? ' · ' + fmtBytes(fl.size) : '') }),
            ro ? null : h('button', { type: 'button', class: 'btn btn-sm btn-outline-danger ms-auto', text: 'Remove', title: 'Remove from this rule (the file stays in the library)',
              on: { click: () => { r.message.files.splice(i, 1); render(); } } })));
        });
        if (ro || r.message.files.length >= 10) return;
        const bar = h('div', { class: 'd-flex flex-wrap gap-2 align-items-center mt-1' });
        if (this.meta.scope.library !== false) {
          const pick = h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', text: '📁 From library' });
          pick.addEventListener('click', () => this.filePicker(pick, {}, (fl) => { add(fl); render(); }));
          bar.appendChild(pick);
        }
        if (this.can('upload')) {
          const inp = h('input', { type: 'file', class: 'form-control form-control-sm w-auto', multiple: true, title: 'Upload to the file library and attach' });
          inp.addEventListener('change', async () => {
            for (const file of inp.files) {
              try { const d = await this.upload('file_upload', file); add(d.file); this.toast('Added ' + d.file.key + ' to the file library.'); }
              catch (e) { this.fail(e); }
            }
            render();
          });
          bar.appendChild(inp);
        }
        box.appendChild(bar);
        box.appendChild(h('div', { class: 'form-text', text: 'Uploads go into the file library, so other rules can use them too. Changes apply when you save the rule. Max ' + this.meta.max_file_mb + ' MB per file.' }));
      };
      render();
      return this.section('Attachments', 'files from the library', box);
    }

    /* ---- library picker */
    async filePicker(anchor, opts, onPick) {
      document.querySelectorAll('.usd-file-pop, .usd-emoji-pop').forEach((p) => p.remove());
      const pop = h('div', { class: 'usd-file-pop card shadow p-2' });
      const close = () => { pop.remove(); document.removeEventListener('mousedown', outside, true); };
      const outside = (ev) => { if (!pop.contains(ev.target) && ev.target !== anchor) close(); };
      const search = h('input', { class: 'form-control form-control-sm mb-2', placeholder: opts.images ? 'Search images' : 'Search files' });
      const grid = h('div', { class: 'usd-file-grid' });
      const foot = h('div', { class: 'border-top pt-2 mt-2 small' });
      pop.append(search, grid, foot);
      anchor.closest('.input-group, .d-flex, div').insertAdjacentElement('afterend', pop);
      setTimeout(() => document.addEventListener('mousedown', outside, true), 0);
      const choose = (fl) => { this.rememberFiles([fl]); onPick(fl); close(); };
      let timer = null;
      const load = async () => {
        clear(grid).appendChild(h('div', { class: 'small text-muted', text: 'Loading…' }));
        let d;
        try { d = await this.api('files_list', { scope: 'library', search: search.value.trim(), images: !!opts.images }); }
        catch (e) { clear(grid); this.fail(e); return; }
        clear(grid);
        this.rememberFiles(d.rows);
        if (!d.rows.length) grid.appendChild(h('div', { class: 'small text-muted', text: search.value ? 'No match.' : (opts.images ? 'No images in the library yet.' : 'The library is empty.') }));
        for (const fl of d.rows) {
          grid.appendChild(h('button', { type: 'button', class: 'usd-file-pick btn btn-sm', title: fl.key + ' — ' + fl.filename + ' (' + fmtBytes(fl.size) + ')',
            on: { mousedown: (ev) => ev.preventDefault(), click: () => choose(fl) } },
            this.thumb(fl, 'usd-pick-thumb'), h('span', { class: 'usd-pick-key', text: fl.key })));
        }
        if (d.total > d.rows.length) grid.appendChild(h('div', { class: 'small text-muted w-100', text: (d.total - d.rows.length) + ' more — type to search.' }));
      };
      search.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(load, 250); });
      if (this.can('upload')) {
        const inp = h('input', { type: 'file', class: 'd-none', accept: opts.images ? 'image/png,image/jpeg,image/gif,image/webp' : null });
        const btn = h('button', { type: 'button', class: 'btn btn-sm btn-outline-primary', text: '⬆ Upload new…' });
        btn.addEventListener('click', () => inp.click());
        inp.addEventListener('change', () => this.busy(btn, async () => {
          if (!inp.files[0]) return;
          const d = await this.upload('file_upload', inp.files[0]);
          this.toast('Added ' + d.file.key + ' to the file library.');
          choose(d.file);
        }));
        foot.append(btn, inp, h('span', { class: 'text-muted ms-2', text: 'Saved to the file library.' }));
      } else foot.remove();
      await load();
      search.focus();
    }

    /* ---- mentions & options */
    sectionOptions(r) {
      const m = r.message;
      const chk = (label, get, set, disabled, help) => h('div', { class: 'form-check' },
        h('input', { class: 'form-check-input', type: 'checkbox', checked: get(), disabled, on: { change: (ev) => set(ev.target.checked) } }),
        h('label', { class: 'form-check-label small' }, label, help ? h('span', { class: 'text-muted', text: ' — ' + help }) : null));
      const nm = !this.editable('mentions'), no = !this.editable('options');
      return this.section('Mentions & options', null, h('div', { class: 'row' },
        h('div', { class: 'col-md-6' },
          h('div', { class: 'small fw-semibold mb-1', text: 'Allow these mentions to notify' }),
          chk('Users (<@id>)', () => m.mentions.users, (v) => { m.mentions.users = v; }, nm),
          chk('Roles (<@&id>)', () => m.mentions.roles, (v) => { m.mentions.roles = v; }, nm),
          chk('@everyone / @here', () => m.mentions.everyone, (v) => { m.mentions.everyone = v; }, nm, 'off by default, so $data can\'t ping everyone')),
        h('div', { class: 'col-md-6' },
          h('div', { class: 'small fw-semibold mb-1', text: 'Options' }),
          chk('Silent', () => m.silent, (v) => { m.silent = v; }, no, 'no push notification'),
          chk('No link previews', () => m.suppress_embeds, (v) => { m.suppress_embeds = v; }, no),
          chk('Escape markdown in variables', () => m.escape_vars, (v) => { m.escape_vars = v; }, no, 'show *, _, ` from $data literally'))));
    }

    /* ---- emoji picker */
    async emojiPicker(anchor, r, onPick) {
      document.querySelectorAll('.usd-emoji-pop, .usd-file-pop').forEach((p) => p.remove());
      const pop = h('div', { class: 'usd-emoji-pop card shadow p-2' });
      const close = () => { pop.remove(); document.removeEventListener('mousedown', outside, true); };
      const outside = (ev) => { if (!pop.contains(ev.target) && ev.target !== anchor) close(); };
      const search = h('input', { class: 'form-control form-control-sm mb-2', placeholder: 'Search server emojis' });
      const grid = h('div', { class: 'usd-emoji-grid' });
      const uni = h('div', { class: 'usd-emoji-grid border-top pt-2 mt-2' });
      for (const e of COMMON_EMOJI) uni.appendChild(h('button', { type: 'button', class: 'btn btn-sm usd-emo', text: e, on: { mousedown: (ev) => ev.preventDefault(), click: () => { onPick(e); close(); } } }));
      pop.append(search, grid, uni);
      anchor.insertAdjacentElement('afterend', pop);
      setTimeout(() => document.addEventListener('mousedown', outside, true), 0);
      let list = [];
      const render = () => {
        clear(grid);
        const q = search.value.trim().toLowerCase();
        const shown = list.filter((e) => !q || e.name.toLowerCase().includes(q)).slice(0, 200);
        if (!shown.length) grid.appendChild(h('div', { class: 'small text-muted', text: r.guild_id ? (list.length ? 'No match.' : 'This server has no custom emojis.') : 'Pick a server to see its custom emojis.' }));
        for (const e of shown) {
          grid.appendChild(h('button', { type: 'button', class: 'btn btn-sm usd-emo', title: ':' + e.name + ':', on: { mousedown: (ev) => ev.preventDefault(), click: () => { onPick(e.code); close(); } } },
            h('img', { src: e.url, alt: ':' + e.name + ':', width: 24, height: 24, loading: 'lazy' })));
        }
      };
      search.addEventListener('input', render);
      if (r.guild_id) {
        grid.appendChild(h('div', { class: 'small text-muted', text: 'Loading…' }));
        try { list = await this.loadEmojis(r.guild_id); } catch (e) { this.fail(e); }
      }
      render();
      search.focus();
    }

    /* ============================================================ PREVIEW (Discord-like) */
    richText(text) {
      // Text with custom emoji tokens rendered as images; everything else stays plain text.
      const frag = document.createDocumentFragment();
      let last = 0;
      for (const m of text.matchAll(EMOJI_RE)) {
        frag.appendChild(document.createTextNode(text.slice(last, m.index)));
        frag.appendChild(h('img', { class: 'usd-inline-emoji', alt: ':' + m[2] + ':', title: ':' + m[2] + ':', src: 'https://cdn.discordapp.com/emojis/' + m[3] + '.' + (m[1] ? 'gif' : 'png') + '?size=48' }));
        last = m.index + m[0].length;
      }
      frag.appendChild(document.createTextNode(text.slice(last)));
      return frag;
    }

    renderPreview(target, d) {
      clear(target);
      const box = h('div', { class: 'usd-preview mt-3' });
      if (!d.ok) { box.appendChild(h('div', { class: 'alert alert-danger py-2 small mb-0', text: 'Cannot build this message: ' + d.error })); target.appendChild(box); return; }
      if (d.passes === false) box.appendChild(h('div', { class: 'alert alert-info py-2 small', text: 'With the sample data the filters do NOT match, so this rule would not send.' }));
      if (d.missing && d.missing.length) box.appendChild(h('div', { class: 'alert alert-warning py-2 small' }, 'No value in the sample for: ', d.missing.map((v) => h('code', { class: 'me-1', text: '${' + v + '}' }))));
      if (d.missing_files && d.missing_files.length) box.appendChild(h('div', { class: 'alert alert-warning py-2 small' }, 'Not in the file library (left out): ', d.missing_files.map((k) => h('code', { class: 'me-1', text: k }))));
      box.appendChild(this.messageView(d.payload, d.attachments || []));
      target.appendChild(box);
    }

    /** Discord-like render. $files lines up with p.attachments (same order) so attachment:// images can be shown. */
    messageView(p, files = []) {
      const bot = this.meta.bot || {};
      const byName = {};
      (p.attachments || []).forEach((a, i) => { if (files[i]) byName[a.filename] = files[i]; });
      const imgEl = (url, cls) => {
        if (/^https?:\/\//.test(url)) return h('img', { class: cls, src: url, alt: '' });
        const fl = url.startsWith('attachment://') ? byName[url.slice(13)] : null;
        if (fl && fl.is_image && this.meta.scope.library !== false) {
          const el = h('img', { class: cls, src: this.fileUrl(fl), alt: fl.filename });
          el.addEventListener('error', () => el.replaceWith(h('span', { class: 'small text-muted', text: '🖼 ' + url })));
          return el;
        }
        return h('span', { class: 'small text-muted', text: '🖼 ' + url });
      };
      const msg = h('div', { class: 'usd-msg' });
      msg.appendChild(h('div', { class: 'usd-msg-head' },
        bot.avatar ? h('img', { src: bot.avatar, class: 'usd-avatar', alt: '' }) : h('span', { class: 'usd-avatar usd-avatar-ph' }),
        h('strong', { text: bot.username || 'Bot' }), h('span', { class: 'usd-bot-tag', text: 'APP' })));
      if (p.content) msg.appendChild(h('div', { class: 'usd-msg-content' }, this.richText(p.content)));
      for (const e of p.embeds || []) {
        const em = h('div', { class: 'usd-embed' });
        if (e.color !== undefined) em.style.borderLeftColor = '#' + e.color.toString(16).padStart(6, '0');
        const main = h('div', { class: 'usd-embed-main' });
        if (e.author) main.appendChild(h('div', { class: 'usd-embed-author' }, e.author.icon_url ? imgEl(e.author.icon_url, '') : null, e.author.name));
        if (e.title) main.appendChild(e.url ? h('a', { class: 'usd-embed-title', href: e.url, target: '_blank', rel: 'noopener noreferrer', text: e.title }) : h('div', { class: 'usd-embed-title', text: e.title }));
        if (e.description) main.appendChild(h('div', { class: 'usd-embed-desc' }, this.richText(e.description)));
        if (e.fields) {
          const fs = h('div', { class: 'usd-embed-fields' });
          for (const f of e.fields) fs.appendChild(h('div', { class: 'usd-embed-field' + (f.inline ? ' inline' : '') }, h('div', { class: 'fw-semibold', text: f.name }), h('div', {}, this.richText(f.value))));
          main.appendChild(fs);
        }
        if (e.image) main.appendChild(h('div', {}, imgEl(e.image.url, 'usd-embed-image')));
        if (e.footer || e.timestamp) main.appendChild(h('div', { class: 'usd-embed-footer' },
          e.footer && e.footer.icon_url ? imgEl(e.footer.icon_url, 'usd-footer-icon') : null,
          [e.footer ? e.footer.text : '', e.timestamp ? new Date(e.timestamp).toLocaleString() : ''].filter(Boolean).join(' • ')));
        em.appendChild(main);
        if (e.thumbnail) em.appendChild(imgEl(e.thumbnail.url, 'usd-embed-thumb'));
        msg.appendChild(em);
      }
      if (p.poll) {
        const pl = h('div', { class: 'usd-poll' }, h('div', { class: 'fw-semibold mb-1', text: p.poll.question.text }),
          h('div', { class: 'small text-muted mb-1', text: (p.poll.allow_multiselect ? 'Select one or more answers' : 'Select one answer') + ' · ' + p.poll.duration + 'h' }));
        for (const a of p.poll.answers) {
          const em = a.poll_media.emoji;
          pl.appendChild(h('div', { class: 'usd-poll-answer' },
            em ? (em.id ? h('img', { class: 'usd-inline-emoji', src: 'https://cdn.discordapp.com/emojis/' + em.id + '.png?size=48', alt: '' }) : em.name + ' ') : null,
            a.poll_media.text || ''));
        }
        msg.appendChild(pl);
      }
      // Files an embed shows as an image are not listed again (Discord hides them too).
      const inEmbeds = new Set();
      for (const e of p.embeds || []) for (const u of [e.image && e.image.url, e.thumbnail && e.thumbnail.url, e.author && e.author.icon_url, e.footer && e.footer.icon_url]) {
        if (u && u.startsWith('attachment://')) inEmbeds.add(u.slice(13));
      }
      (p.attachments || []).forEach((a, i) => {
        if (inEmbeds.has(a.filename)) return;
        const fl = files[i];
        if (fl && fl.is_image && this.meta.scope.library !== false) {
          const el = h('img', { class: 'usd-attach-image', src: this.fileUrl(fl), alt: a.filename });
          el.addEventListener('error', () => el.replaceWith(h('div', { class: 'usd-attach', text: '📎 ' + a.filename })));
          msg.appendChild(h('div', { class: 'usd-attach' }, el));
        } else msg.appendChild(h('div', { class: 'usd-attach', text: '📎 ' + a.filename }));
      });
      return msg;
    }

    /* ============================================================ FILES (library) */
    viewFiles() {
      const st = this.fileState;
      const head = h('div', { class: 'd-flex flex-wrap gap-2 align-items-center mb-2' });
      if (this.can('call_files')) {
        const seg = h('div', { class: 'btn-group btn-group-sm', role: 'group' });
        for (const [k, label, help] of [['library', 'Library', 'Files you upload and reuse in rules'], ['call', 'From events', 'Files that came in with usDiscord() calls, kept for Retry and removed with the log']]) {
          seg.appendChild(h('button', { type: 'button', class: 'btn ' + (st.scope === k ? 'btn-primary' : 'btn-outline-primary'), text: label, title: help,
            on: { click: () => { st.scope = k; st.page = 1; this.show('files'); } } }));
        }
        head.appendChild(seg);
      }
      const search = h('input', { class: 'form-control form-control-sm w-auto flex-grow-1', placeholder: st.scope === 'call' ? 'Search filename' : 'Search key or filename', value: st.search });
      let timer = null;
      search.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(() => { st.search = search.value.trim(); st.page = 1; this.loadFiles(); }, 300); });
      head.appendChild(search);
      this.body.appendChild(head);

      if (st.scope === 'library' && this.can('upload')) {
        const inp = h('input', { type: 'file', class: 'form-control form-control-sm', multiple: true });
        const key = h('input', { class: 'form-control form-control-sm font-monospace', placeholder: 'key (optional, e.g. logo)', maxlength: 64, pattern: '[a-z0-9][a-z0-9_\\-]*' });
        const btn = h('button', { type: 'submit', class: 'btn btn-sm btn-success', text: 'Upload' });
        this.body.appendChild(h('form', { class: 'usd-upload border rounded p-2 mb-3', on: { submit: (ev) => { ev.preventDefault(); this.busy(btn, async () => {
          const files = [...inp.files];
          if (!files.length) throw new Error('Choose a file first.');
          if (files.length > 1 && key.value.trim()) throw new Error('A key can only be given when uploading one file.');
          for (const f of files) {
            try { const d = await this.upload('file_upload', f, key.value.trim() ? { key: key.value.trim().toLowerCase() } : {}); this.toast('Added ' + d.file.key + '.'); }
            catch (e) { this.fail(e); }
          }
          inp.value = ''; key.value = '';
          this.loadFiles();
        }); } } },
          h('div', { class: 'row g-2 align-items-center' },
            h('div', { class: 'col-md-6' }, inp), h('div', { class: 'col-md-4' }, key), h('div', { class: 'col-md-2 d-grid' }, btn)),
          h('div', { class: 'form-text', text: 'The key is how rules and code refer to the file (file:logo). It is permanent; use Replace to change the file itself. Without a key, one is made from the filename. Max ' + this.meta.max_file_mb + ' MB per file.' })));
      }
      this.fileList = h('div');
      this.body.appendChild(this.fileList);
      this.loadFiles();
    }

    async loadFiles() {
      const st = this.fileState;
      clear(this.fileList).appendChild(h('div', { class: 'text-muted small p-2', text: 'Loading…' }));
      let d;
      try { d = await this.api('files_list', { scope: st.scope, search: st.search, page: st.page }); }
      catch (e) { clear(this.fileList); this.fail(e); return; }
      clear(this.fileList);
      this.rememberFiles(d.rows);
      const stats = d.stats || {};
      const statLine = [];
      if (stats.library) statLine.push('Library: ' + stats.library.count + ' file' + (stats.library.count === 1 ? '' : 's') + ', ' + fmtBytes(stats.library.bytes));
      if (stats.call) statLine.push('From events: ' + stats.call.count + ', ' + fmtBytes(stats.call.bytes));
      if (statLine.length) this.fileList.appendChild(h('div', { class: 'small text-muted mb-2', text: statLine.join(' · ') + ' (stored in the database)' }));
      if (!d.rows.length) {
        this.fileList.appendChild(h('div', { class: 'text-muted small border rounded p-3', text: st.search ? 'No match.'
          : st.scope === 'call' ? 'No files from events. They appear when usDiscord() is called with [\'files\' => ...].' : 'The library is empty. Upload a logo or image to use it in any rule.' }));
        return;
      }
      if (st.scope === 'call') this.fileList.appendChild(this.callFileTable(d.rows));
      else {
        const grid = h('div', { class: 'row g-2' });
        for (const f of d.rows) grid.appendChild(h('div', { class: 'col-sm-6 col-lg-4 col-xxl-3' }, this.fileCard(f)));
        this.fileList.appendChild(grid);
      }
      const pages = Math.max(1, Math.ceil(d.total / d.per_page));
      if (pages > 1) this.fileList.appendChild(h('div', { class: 'd-flex align-items-center gap-2 small mt-2' },
        h('span', { class: 'text-muted me-auto', text: d.total + ' files' }),
        h('button', { class: 'btn btn-sm btn-outline-secondary', text: '‹ Prev', disabled: d.page <= 1, on: { click: () => { st.page--; this.loadFiles(); } } }),
        h('span', { text: 'Page ' + d.page + ' / ' + pages }),
        h('button', { class: 'btn btn-sm btn-outline-secondary', text: 'Next ›', disabled: d.page >= pages, on: { click: () => { st.page++; this.loadFiles(); } } })));
    }

    fileCard(f) {
      const used = f.used_by.length + f.used_by_hidden;
      const usedEl = used
        ? h('details', { class: 'small' }, h('summary', { text: 'Used by ' + used + ' rule' + (used > 1 ? 's' : '') }),
            h('ul', { class: 'mb-0 ps-3' }, f.used_by.map((r) => h('li', {}, h('code', { text: r.event }), ' › ' + (r.name || 'Rule #' + r.id) + (r.enabled ? '' : ' (off)'))),
              f.used_by_hidden ? h('li', { class: 'text-muted', text: f.used_by_hidden + ' rule(s) of other events' }) : null))
        : h('div', { class: 'small text-muted', text: 'Not used by any rule' });
      const copy = h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', text: 'Copy file:' + f.key, title: 'Paste into an embed image field, or use the key in code' });
      copy.addEventListener('click', () => {
        const t = 'file:' + f.key;
        if (navigator.clipboard) navigator.clipboard.writeText(t).then(() => this.toast('Copied ' + t + '.'), () => this.toast(t, 'info'));
        else this.toast(t, 'info');
      });
      const actions = h('div', { class: 'd-flex flex-wrap gap-1 mt-2' }, copy,
        h('a', { class: 'btn btn-sm btn-outline-secondary', href: this.fileUrl(f, true), text: 'Download' }));
      if (this.can('replace_files')) {
        const inp = h('input', { type: 'file', class: 'd-none' });
        const btn = h('button', { type: 'button', class: 'btn btn-sm btn-outline-primary', text: 'Replace', title: 'Upload a new version; every rule using ' + f.key + ' sends it from now on' });
        btn.addEventListener('click', () => inp.click());
        inp.addEventListener('change', () => this.busy(btn, async () => {
          if (!inp.files[0]) return;
          await this.upload('file_replace', inp.files[0], { key: f.key });
          this.toast(f.key + ' replaced.');
          this.loadFiles();
        }));
        actions.append(btn, inp);
      }
      if (this.can('delete_files')) {
        actions.appendChild(h('button', { type: 'button', class: 'btn btn-sm btn-outline-danger', text: 'Delete', disabled: used > 0,
          title: used ? 'Remove it from the rules that use it first' : null,
          on: { click: (ev) => {
            const warn = f.messages ? '\n\n' + f.messages + ' logged message(s) sent this file; they can no longer be retried.' : '';
            if (!confirm('Delete "' + f.key + '" from the file library?' + warn)) return;
            this.busy(ev.target, async () => { await this.api('file_delete', { key: f.key }); delete this.fileInfo[f.key]; this.toast(f.key + ' deleted.'); this.loadFiles(); });
          } } }));
      }
      return h('div', { class: 'card h-100 usd-file-card' }, this.thumb(f),
        h('div', { class: 'card-body p-2' },
          h('code', { class: 'd-block text-truncate', text: f.key, title: f.key }),
          h('div', { class: 'small text-truncate', text: f.filename, title: f.filename }),
          h('div', { class: 'small text-muted', text: fmtBytes(f.size) + ' · ' + (f.updated_at || f.created_at || '').slice(0, 10) + (f.uploaded_by_name ? ' · ' + f.uploaded_by_name : '') }),
          usedEl, actions));
    }

    callFileTable(rows) {
      const tbody = h('tbody');
      for (const f of rows) {
        tbody.appendChild(h('tr', {},
          h('td', {}, this.thumb(f, 'usd-mini-thumb')),
          h('td', { class: 'small' }, h('div', { text: f.filename }), h('div', { class: 'text-muted', text: f.mime })),
          h('td', { class: 'small text-nowrap', text: fmtBytes(f.size) }),
          h('td', { class: 'small text-nowrap', text: f.created_at }),
          h('td', { class: 'small', text: f.messages ? f.messages + ' message' + (f.messages > 1 ? 's' : '') : 'none (removed within an hour)' }),
          h('td', { class: 'text-end text-nowrap' },
            h('a', { class: 'btn btn-sm btn-outline-secondary me-1', href: this.fileUrl(f, true), text: 'Download' }),
            this.can('delete_files') ? h('button', { class: 'btn btn-sm btn-outline-danger', text: 'Delete', on: { click: (ev) => {
              if (!confirm('Delete ' + f.filename + '?' + (f.messages ? ' The ' + f.messages + ' logged message(s) that sent it can no longer be retried.' : ''))) return;
              this.busy(ev.target, async () => { await this.api('file_delete', { id: f.id }); this.loadFiles(); });
            } } }) : null)));
      }
      return h('div', {},
        h('div', { class: 'small text-muted mb-2', text: 'These came in with usDiscord(..., [\'files\' => ...]) calls. They are kept so Retry can resend them, and are removed automatically with their log entries (' + ((this.meta.settings && this.meta.settings.retention_days) || 90) + ' days).' }),
        h('div', { class: 'table-responsive' }, h('table', { class: 'table table-sm align-middle' },
          h('thead', {}, h('tr', {}, ...['', 'File', 'Size', 'Received', 'Logged in', ''].map((t) => h('th', { class: 'small', text: t })))), tbody)));
    }

    /* ============================================================ LOG */
    viewLog() {
      const st = this.logState;
      const status = h('select', { class: 'form-select form-select-sm' },
        h('option', { value: '', text: 'All statuses' }), ...['sent', 'failed', 'pending'].map((s) => h('option', { value: s, text: s, selected: st.status === s })));
      const ev = h('select', { class: 'form-select form-select-sm' }, h('option', { value: '', text: 'All events' }),
        ...(this.meta.event_names || []).map((n) => h('option', { value: n, text: n, selected: st.event === n })));
      const search = h('input', { class: 'form-control form-control-sm', placeholder: 'Search event, rule, error', value: st.search });
      const go = () => { st.status = status.value; st.event = ev.value; st.search = search.value.trim(); st.page = 1; this.loadLog(); };
      status.addEventListener('change', go); ev.addEventListener('change', go);
      search.addEventListener('keydown', (e) => { if (e.key === 'Enter') go(); });
      this.logTable = h('div');
      this.body.append(h('div', { class: 'row g-2 mb-2' },
        h('div', { class: 'col-md-3' }, status), h('div', { class: 'col-md-3' }, ev), h('div', { class: 'col-md-4' }, search),
        h('div', { class: 'col-md-2 d-grid' }, h('button', { class: 'btn btn-sm btn-outline-secondary', text: '↻ Refresh', on: { click: go } }))), this.logTable);
      this.loadLog();
    }

    async loadLog() {
      const st = this.logState;
      clear(this.logTable).appendChild(h('div', { class: 'text-muted small p-2', text: 'Loading…' }));
      let d;
      try { d = await this.api('logs', { status: st.status, event: st.event, search: st.search, page: st.page }); }
      catch (e) { clear(this.logTable); this.fail(e); return; }
      clear(this.logTable);
      if (!d.rows.length) { this.logTable.appendChild(h('div', { class: 'text-muted small border rounded p-3', text: 'No messages yet.' })); return; }
      const tbody = h('tbody');
      const badge = { sent: 'text-bg-success', failed: 'text-bg-danger', pending: 'text-bg-warning' };
      for (const r of d.rows) {
        const detailRow = h('tr', { class: 'd-none' }, h('td', { colspan: 7 }));
        const actions = h('td', { class: 'text-end text-nowrap' });
        if (this.can('details')) actions.appendChild(h('button', { class: 'btn btn-sm btn-outline-secondary me-1', text: 'Details', on: { click: (e) => this.logDetails(e.target, r.id, detailRow) } }));
        if (this.can('retry') && r.status === 'failed' && !r.retryable) actions.appendChild(h('span', { class: 'small text-muted', text: 'can\'t retry',
          title: r.files_missing ? 'A file it sent was deleted from the file library.' : 'It failed before it could be built; fix the rule and send again.' }));
        if (this.can('retry') && r.status === 'failed' && r.retryable) actions.appendChild(h('button', { class: 'btn btn-sm btn-warning', text: 'Retry', on: { click: (e) => this.busy(e.target, async () => {
          const res = await this.api('log_retry', { id: r.id });
          if (res.ok) this.toast('Message #' + r.id + ' sent.'); else this.toast('Retry failed: ' + (res.error || res.status), 'danger');
          this.loadLog();
        }) } }));
        tbody.append(h('tr', {},
          h('td', { class: 'small text-nowrap', text: r.created_at }),
          h('td', {}, h('code', { class: 'small', text: r.event_name }), r.source !== 'call' ? h('span', { class: 'badge text-bg-light border ms-1', text: r.source }) : null),
          h('td', { class: 'small', text: r.rule_name || (r.rule_id ? '#' + r.rule_id : '') }),
          h('td', { class: 'small', text: this.channelLabel(r.guild_id, r.channel_id, r.dm_user_id) }),
          h('td', {}, h('span', { class: 'badge ' + (badge[r.status] || 'text-bg-secondary'), text: r.status }), r.attempts > 1 ? h('span', { class: 'small text-muted ms-1', text: '×' + r.attempts }) : null),
          h('td', { class: 'small text-danger usd-err', text: r.error || '', title: r.error || null }),
          actions), detailRow);
      }
      this.logTable.appendChild(h('div', { class: 'table-responsive' }, h('table', { class: 'table table-sm align-middle usd-log' },
        h('thead', {}, h('tr', {}, ...['Time', 'Event', 'Rule', 'Channel', 'Status', 'Error', ''].map((t) => h('th', { class: 'small', text: t })))), tbody)));
      const pages = Math.max(1, Math.ceil(d.total / d.per_page));
      this.logTable.appendChild(h('div', { class: 'd-flex align-items-center gap-2 small' },
        h('span', { class: 'text-muted me-auto', text: d.total + ' messages' }),
        h('button', { class: 'btn btn-sm btn-outline-secondary', text: '‹ Newer', disabled: d.page <= 1, on: { click: () => { this.logState.page--; this.loadLog(); } } }),
        h('span', { text: 'Page ' + d.page + ' / ' + pages }),
        h('button', { class: 'btn btn-sm btn-outline-secondary', text: 'Older ›', disabled: d.page >= pages, on: { click: () => { this.logState.page++; this.loadLog(); } } })));
    }

    async logDetails(btn, id, row) {
      if (!row.classList.contains('d-none')) { row.classList.add('d-none'); return; }
      await this.busy(btn, async () => {
        const d = await this.api('log_get', { id });
        const e = d.entry;
        const cell = clear(row.firstChild);
        const meta = h('div', { class: 'small text-muted mb-2', text: [
          'Message #' + e.id, e.username ? 'triggered by ' + e.username : null, 'attempts: ' + e.attempts,
          e.http_status ? 'HTTP ' + e.http_status : null, e.sent_at ? 'sent ' + e.sent_at : null,
          e.discord_message_id ? 'Discord id ' + e.discord_message_id : null].filter(Boolean).join(' · ') });
        cell.appendChild(meta);
        if (e.error) cell.appendChild(h('div', { class: 'alert alert-danger py-1 small', text: e.error }));
        if (e.payload) {
          cell.appendChild(this.messageView(e.payload, e.files || []));
          cell.appendChild(h('details', { class: 'mt-2' }, h('summary', { class: 'small', text: 'Raw payload' }), h('pre', { class: 'usd-pre small', text: JSON.stringify(e.payload, null, 2) })));
        }
        if (e.files && e.files.length) cell.appendChild(h('div', { class: 'small mt-1', text: 'Files: ' + e.files.map((f) => (f.key ? f.key + ' / ' : '') + f.filename + ' (' + fmtBytes(f.size) + ')').join(', ') }));
        if (e.files_missing) cell.appendChild(h('div', { class: 'small text-warning mt-1', text: e.files_missing + ' file(s) of this message were deleted from the file library since.' }));
        row.classList.remove('d-none');
      });
    }

    /* ============================================================ SETTINGS (admin) */
    viewSettings() {
      const s = this.meta.settings;
      const wrap = h('div', { class: 'row g-3' });

      // Bot connection
      const bot = h('div', { class: 'card h-100' }, h('div', { class: 'card-header fw-semibold', text: 'Bot connection' }));
      const bb = h('div', { class: 'card-body' });
      if (s.has_token && s.bot) {
        bb.appendChild(h('div', { class: 'd-flex align-items-center gap-2 mb-3' },
          s.bot.avatar ? h('img', { src: s.bot.avatar, class: 'usd-avatar', alt: '' }) : h('span', { class: 'usd-avatar usd-avatar-ph' }),
          h('div', {}, h('div', { class: 'fw-semibold', text: s.bot.username }), h('div', { class: 'small text-muted', text: 'Application id ' + s.bot.id }))));
        bb.appendChild(h('div', { class: 'd-flex flex-wrap gap-2 mb-3' },
          h('button', { class: 'btn btn-sm btn-outline-primary', text: 'Test connection', on: { click: (ev) => this.busy(ev.target, async () => {
            const d = await this.api('token_test');
            this.meta.settings = d.settings; this.meta.bot = d.bot;
            this.toast('Connected as ' + d.bot.username + (d.guilds !== null ? ' · in ' + d.guilds + ' server(s)' : '') + '.');
          }) } }),
          s.invite_url ? h('a', { class: 'btn btn-sm btn-primary', href: s.invite_url, target: '_blank', rel: 'noopener noreferrer', text: 'Invite bot to a server' }) : null,
          h('button', { class: 'btn btn-sm btn-outline-danger', text: 'Remove token', on: { click: (ev) => {
            if (!confirm('Remove the bot token? Nothing will be sent until a new token is set.')) return;
            this.busy(ev.target, async () => { const d = await this.api('token_clear'); this.meta.settings = d.settings; this.meta.connected = false; this.meta.bot = null; this.guilds = null; this.show('settings'); });
          } } })));
      } else {
        bb.appendChild(h('ol', { class: 'small ps-3' },
          h('li', {}, 'Open the ', h('a', { href: 'https://discord.com/developers/applications', target: '_blank', rel: 'noopener noreferrer', text: 'Discord Developer Portal' }), ', create an application, then open ', h('strong', { text: 'Bot' }), '.'),
          h('li', {}, 'Click ', h('strong', { text: 'Reset Token' }), ', copy it and paste it below. It is stored encrypted and never shown again.'),
          h('li', {}, 'After saving, use ', h('strong', { text: 'Invite bot to a server' }), ' to add it to your server.')));
      }
      const tok = h('input', { type: 'password', class: 'form-control form-control-sm', placeholder: s.has_token ? 'Paste a new token to replace the current one' : 'Bot token', autocomplete: 'off' });
      const saveTok = h('button', { class: 'btn btn-sm btn-success', type: 'submit', text: s.has_token ? 'Replace token' : 'Save token' });
      bb.appendChild(h('form', { class: 'input-group', on: { submit: (ev) => { ev.preventDefault(); this.busy(saveTok, async () => {
        const d = await this.api('token_set', { bot_token: tok.value });
        tok.value = '';
        this.meta.settings = d.settings; this.meta.connected = true; this.meta.bot = d.settings.bot; this.guilds = null; this.channels = {}; this.emojis = {};
        this.toast('Bot connected as ' + d.settings.bot.username + '.');
        this.show('settings');
      }); } } }, tok, saveTok));
      bot.appendChild(bb);

      // General
      const ret = h('input', { type: 'number', class: 'form-control form-control-sm', min: 1, max: 3650, value: s.retention_days });
      const mb = h('input', { type: 'number', class: 'form-control form-control-sm', min: 1, max: 500, value: s.max_file_mb });
      const samples = h('input', { type: 'checkbox', class: 'form-check-input', id: 'usd-samples', checked: s.store_samples });
      const saveGen = h('button', { class: 'btn btn-sm btn-primary', type: 'submit', text: 'Save settings' });
      const gen = h('div', { class: 'card h-100' }, h('div', { class: 'card-header fw-semibold', text: 'General' }),
        h('form', { class: 'card-body', on: { submit: (ev) => { ev.preventDefault(); this.busy(saveGen, async () => {
          const d = await this.api('settings_save', { retention_days: parseInt(ret.value, 10), max_file_mb: parseInt(mb.value, 10), store_samples: samples.checked });
          this.meta.settings = d.settings; this.meta.max_file_mb = d.settings.max_file_mb;
          this.toast('Settings saved.');
        }); } } },
          h('div', { class: 'mb-2' }, h('label', { class: 'form-label small mb-0', text: 'Keep the delivery log for (days)' }), ret,
            h('div', { class: 'form-text', text: 'Old entries are cleaned up automatically (once a day, when an event fires). No cron needed.' })),
          h('div', { class: 'mb-2' }, h('label', { class: 'form-label small mb-0', text: 'Max attachment size (MB per file)' }), mb,
            h('div', { class: 'form-text', text: 'Discord allows 10 MB per file on servers without boosts.' + (s.php_upload_limit ? ' This server\'s PHP accepts uploads up to ' + fmtBytes(s.php_upload_limit) + ' (a proxy such as nginx may allow less).' : '') }),
            s.php_upload_limit && s.php_upload_limit < s.max_file_mb * 1048576 ? h('div', { class: 'small text-warning', text: '⚠ PHP\'s upload limit (' + fmtBytes(s.php_upload_limit) + ') is lower than this setting, so larger uploads from the browser will fail. Raise upload_max_filesize and post_max_size in php.ini. Files passed to usDiscord() from code are not affected.' }) : null),
          h('div', { class: 'form-check mb-3' }, samples, h('label', { class: 'form-check-label small', for: 'usd-samples', text: 'Store the last $data of each event (variable picker, previews, test sends)' }),
            h('div', { class: 'form-text', text: 'Turn off if your event data contains personal information you don\'t want kept.' })),
          saveGen));
      const enc = s.encryption;
      if (enc && !enc.ok) {
        const file = enc.path ? enc.path.split('/').pop() : '.userspice.<cookie_name>.env';
        const cmd = 'sudo sh -c \'printf "ENCRYPTION_KEY=%s\\n" "$(openssl rand -hex 32)" > ' + enc.path + '\'\n'
          + 'sudo chown root:www-data ' + enc.path + '\nsudo chmod 0640 ' + enc.path;
        this.body.appendChild(h('div', { class: 'alert alert-danger' },
          h('div', { class: 'fw-semibold', text: 'Encryption key: not available' }),
          h('div', { class: 'small mb-2', text: enc.message }),
          h('div', { class: 'small' }, 'The bot token is stored encrypted with UserSpice\'s key, so the token can\'t be saved until the key exists. ',
            'Create it on the web server (outside the web root, readable by the web server user), then reload this page:'),
          h('pre', { class: 'usd-pre small mt-2 mb-2', text: cmd }),
          h('div', { class: 'small', text: 'Back up ' + file + ' separately from the database. If it is lost, encrypted values (the bot token) must be entered again.' })));
      } else if (enc) {
        bb.appendChild(h('div', { class: 'small text-muted mt-2', text: '🔒 Encryption key: ' + (enc.state === 'present' ? 'found' : 'will be created on first save') + (enc.path ? ' (' + enc.path + ')' : '') }));
      }
      wrap.append(h('div', { class: 'col-lg-6' }, bot), h('div', { class: 'col-lg-6' }, gen));
      const logBox = h('div', { class: 'card' }, h('div', { class: 'card-header fw-semibold', text: 'Log events' }),
        h('div', { class: 'card-body small text-muted', text: 'Loading…' }));
      wrap.append(h('div', { class: 'col-12' }, logBox));
      this.api('log_events_get').then((d) => this.renderLogEvents(logBox, d)).catch((e) => this.fail(e));
      const setup = this.docsFrom('usd-setup-tpl');
      if (setup) {
        // Open until a bot is connected, then folded away.
        wrap.prepend(h('div', { class: 'col-12' }, h('details', { class: 'card', open: !(s.has_token && s.bot) },
          h('summary', { class: 'card-header fw-semibold usd-summary', text: 'Setup guide' }),
          h('div', { class: 'card-body' }, setup))));
      }
      this.body.appendChild(wrap);
    }

    /* UserSpice log entries (logger()) → Discord events "log.<type>" */
    async openEventFromSettings(name) {
      this.show('events');
      await this.refreshEvents();
      this.openEvent(name);
    }

    renderLogEvents(box, d) {
      const cfg = d.config;
      const body = h('div', { class: 'card-body' });
      clear(box).append(h('div', { class: 'card-header fw-semibold', text: 'Log events' }), body);
      body.appendChild(h('p', { class: 'small text-muted mb-2' },
        'Turn UserSpice log entries into Discord events, for example to get a message when rate limiting blocks someone. ',
        'Each log type you tick becomes an event named ', h('code', { text: 'log.<type>' }), ' (e.g. ', h('code', { text: 'log.ratelimit' }),
        '). Give that event a rule in the Events tab: a channel, or a direct message to you.'));
      const st = d.status;
      body.appendChild(h('div', { class: 'alert py-2 small ' + (!st.active ? 'alert-warning' : st.core_changed ? 'alert-warning' : 'alert-success'), text: (st.active ? '✓ ' : '⚠ ') + st.message }));

      const types = new Map();   // lower-case type => { type, count, last }
      for (const k of d.known) types.set(k.type.toLowerCase(), k);
      for (const t of cfg.types) if (!types.has(t.toLowerCase())) types.set(t.toLowerCase(), { type: t, count: 0, last: null });
      const picked = new Set(cfg.types.map((t) => t.toLowerCase()));

      const enabled = h('input', { type: 'checkbox', class: 'form-check-input', id: 'usd-le-on-' + this.pid, checked: cfg.enabled, role: 'switch' });
      const throttle = h('input', { type: 'number', class: 'form-control form-control-sm', min: 0, max: 1440, value: cfg.throttle, style: 'max-width:7rem' });
      body.appendChild(h('div', { class: 'row g-3 align-items-end mb-2' },
        h('div', { class: 'col-md-6' }, h('div', { class: 'form-check form-switch' }, enabled,
          h('label', { class: 'form-check-label', for: enabled.id, text: 'Send events for the ticked log types' }))),
        h('div', { class: 'col-md-6' }, h('label', { class: 'form-label small mb-0', text: 'At most one message per type every (minutes)' }), throttle,
          h('div', { class: 'form-text', text: 'Entries in between are counted and reported with the next message (${count}, ${ips}). 0 = a message for every entry.' }))));

      const filter = h('input', { class: 'form-control form-control-sm mb-2', placeholder: 'Filter log types…', style: 'max-width:20rem' });
      const tbody = h('tbody');
      const name = (t) => 'log.' + t.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
      const draw = () => {
        clear(tbody);
        const q = filter.value.trim().toLowerCase();
        const rows = [...types.values()].sort((a, b) => (picked.has(b.type.toLowerCase()) - picked.has(a.type.toLowerCase())) || (b.count - a.count));
        for (const t of rows) {
          const key = t.type.toLowerCase();
          if (q && !key.includes(q) && !picked.has(key)) continue;
          const ev = d.events[name(t.type)];
          const pend = d.pending[name(t.type)];
          const cb = h('input', { type: 'checkbox', class: 'form-check-input', checked: picked.has(key),
            on: { change: (e) => { if (e.target.checked) picked.add(key); else picked.delete(key); } } });
          let rules = null;
          if (ev && picked.has(key)) {
            rules = h('span', {}, h('span', { class: ev.active_rules ? 'text-success' : 'text-warning', text: ev.active_rules ? ev.active_rules + ' active rule' + (ev.active_rules > 1 ? 's' : '') : 'no rules yet' }), ' ',
              h('a', { href: '#', text: ev.active_rules ? 'Edit →' : 'Set up →', on: { click: (e) => { e.preventDefault(); this.openEventFromSettings(ev.name); } } }));
          }
          tbody.appendChild(h('tr', {},
            h('td', {}, cb), h('td', {}, h('span', { text: t.type })),
            h('td', { class: 'text-muted text-end', text: t.count ? String(t.count) : '' }),
            h('td', { class: 'text-muted text-nowrap', text: t.last || '' }),
            h('td', {}, h('code', { text: name(t.type) })),
            h('td', {}, rules, pend && pend.pending ? h('div', { class: 'text-muted', text: pend.pending + ' counted, waiting for the window' }) : null)));
        }
        if (!tbody.firstChild) tbody.appendChild(h('tr', {}, h('td', { colspan: 6, class: 'text-muted', text: 'No log types match.' })));
      };
      filter.addEventListener('input', draw);
      draw();
      const custom = h('input', { class: 'form-control form-control-sm', maxlength: 100, placeholder: 'Another log type (exact name used in logger())' });
      const addCustom = () => {
        const t = custom.value.trim();
        if (!t) return;
        if (t.toLowerCase() === 'discord') { this.toast('The plugin\'s own log type can\'t be watched (it would loop).', 'warning'); return; }
        if (!types.has(t.toLowerCase())) types.set(t.toLowerCase(), { type: t, count: 0, last: null });
        picked.add(t.toLowerCase());
        custom.value = '';
        draw();
      };
      custom.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); addCustom(); } });
      body.append(filter,
        h('div', { class: 'table-responsive', style: 'max-height:24rem;overflow-y:auto' }, h('table', { class: 'table table-sm small align-middle mb-2' },
          h('thead', {}, h('tr', {}, h('th', {}), h('th', { text: 'Log type' }), h('th', { class: 'text-end', text: 'Recent' }), h('th', { text: 'Last seen' }), h('th', { text: 'Event' }), h('th', { text: 'Rules' }))),
          tbody)),
        h('div', { class: 'input-group input-group-sm mb-3', style: 'max-width:32rem' }, custom,
          h('button', { type: 'button', class: 'btn btn-outline-secondary', text: 'Add', on: { click: addCustom } })),
        h('div', { class: 'form-text mb-2', text: '"Recent" counts the latest 20,000 rows of the UserSpice log. A few core entries (normal logins) are written without logger() and can\'t trigger events.' }));
      const save = h('button', { class: 'btn btn-sm btn-primary', text: 'Save log events', on: { click: (e) => this.busy(e.target, async () => {
        const chosen = [...types.values()].filter((t) => picked.has(t.type.toLowerCase())).map((t) => t.type);
        const nd = await this.api('log_events_save', { enabled: enabled.checked, throttle: Number.isNaN(parseInt(throttle.value, 10)) ? 15 : parseInt(throttle.value, 10), types: chosen });
        this.renderLogEvents(box, nd);
        this.toast('Log events saved.' + (nd.config.enabled && nd.config.types.length ? ' Add a rule to each event (Set up →) to choose where messages go.' : ''));
      }) } });
      body.appendChild(save);
    }
  }

  const boot = () => document.querySelectorAll('[data-usd-panel]').forEach((el) => {
    if (el.dataset.usdReady) return;
    el.dataset.usdReady = '1';
    new Panel(el).init();
  });
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
