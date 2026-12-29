/* global Craft, Garnish, $ */
(() => {
  'use strict';

  const t = (message, params) => Craft.t('data-export-builder', message, params);

  /** Makes an element. Text always goes in as text, never as HTML. */
  const el = (tag, attributes = {}, ...children) => {
    const node = document.createElement(tag);
    for (const [name, value] of Object.entries(attributes)) {
      if (name === 'on') {
        Object.entries(value).forEach(([event, handler]) => node.addEventListener(event, handler));
      } else if (value === true) {
        node.setAttribute(name, '');
      } else if (value !== false && value !== null && value !== undefined) {
        node.setAttribute(name, value);
      }
    }
    node.append(...children.filter((child) => child !== null));
    return node;
  };

  const select = (name, options, value, attributes = {}) => {
    // Keep a value that is gone in sight. Quietly choosing another one would change the export.
    if (value && !options.some((option) => option.value === value)) {
      options = [{ value, label: `${value} (?)` }, ...options];
    }
    const input = el('select', { name, ...attributes }, ...options.map((option) => el('option', { value: option.value }, option.label)));
    input.value = value;
    if (input.selectedIndex < 0) {
      input.selectedIndex = 0;
    }
    return { input, wrapper: el('div', { class: 'select' }, input) };
  };

  const errorMessage = (error) => error?.response?.data?.message;

  /* Running an export and waiting for it */

  const waiting = new Set();

  const showRun = (run) => {
    document.querySelectorAll(`[data-deb-run="${run.id}"]`).forEach((node) => {
      node.outerHTML = run.html;
    });
  };

  const waitForRun = async (id) => {
    if (waiting.has(id)) {
      return;
    }
    waiting.add(id);

    for (let delay = 700, failures = 0; failures < 5; delay = Math.min(delay * 1.3, 4000)) {
      await new Promise((resolve) => setTimeout(resolve, delay));
      try {
        const { data } = await Craft.sendActionRequest('GET', 'data-export-builder/export/status', { params: { runId: id } });
        failures = 0;
        showRun(data.run);
        if (!data.run.active) {
          break;
        }
      } catch {
        failures++;
      }
    }
    waiting.delete(id);
  };

  const startRun = async (button, action, data) => {
    button.disabled = true;
    button.classList.add('loading');
    try {
      const { run } = (await Craft.sendActionRequest('POST', action, { data })).data;
      if (!button.isConnected || button.hasAttribute('data-deb-retry') || button.hasAttribute('data-reload')) {
        // The history gets a new line.
        window.location.hash = document.getElementById('history') ? 'history' : '';
        window.location.reload();
        return;
      }

      document.querySelectorAll(`[data-deb-latest="${run.templateId}"]`).forEach((node) => {
        node.innerHTML = run.html;
      });
      if (run.active) {
        Craft.cp.runQueue();
        waitForRun(run.id);
      } else if (run.status === 'failed') {
        Craft.cp.displayError(run.message);
      }
    } catch (error) {
      Craft.cp.displayError(errorMessage(error));
    }
    button.disabled = false;
    button.classList.remove('loading');
  };

  document.addEventListener('click', (event) => {
    const start = event.target.closest('[data-deb-start]');
    const retry = event.target.closest('[data-deb-retry]');
    if (start) {
      startRun(start, 'data-export-builder/export/run', { templateId: start.dataset.debStart });
    } else if (retry) {
      startRun(retry, 'data-export-builder/export/retry', { runId: retry.dataset.debRetry });
    }
  });

  Garnish.$doc.ready(() => {
    document.querySelectorAll('[data-deb-run][data-active]').forEach((node) => waitForRun(Number(node.dataset.debRun)));

    const importForm = document.querySelector('[data-deb-import]');
    if (importForm) {
      const input = importForm.querySelector('[type=file]');
      importForm.querySelector('button').addEventListener('click', () => input.click());
      input.addEventListener('change', () => input.files.length && importForm.submit());
    }
  });

  /* The editor */

  Craft.ExportBuilderEditor = class {
    constructor(form, settings) {
      this.form = form;
      this.settings = settings;
      this.payload = settings.payload;
      this.nextKey = 0;
      this.find = (name) => form.querySelector(`[data-deb-${name}]`);

      this.sorter = new Garnish.DragSort({
        axis: 'y',
        handle: '.move',
        // Garnish skips buttons, but the handle is one so that it also works with the keyboard.
        ignoreHandleSelector: null,
        onSortChange: () => this.columnsChanged(),
      });

      settings.columns.forEach((column) => this.addColumn(column));
      this.renderFields();
      this.renderPresets();
      this.columnsChanged();
      settings.conditions.forEach((condition) => this.addCondition(condition));
      settings.relations.forEach((relation) => this.addRelation(relation));
      this.updateSections();
      this.updateConditionalFields();

      this.find('search').addEventListener('input', () => this.search());
      // Enter would save the whole form.
      this.find('search').addEventListener('keydown', (event) => event.key === 'Enter' && event.preventDefault());
      this.find('add-condition').addEventListener('click', () => this.addCondition({}, true));
      // Only there in Pro.
      this.find('add-custom')?.addEventListener('click', () => this.addCustomColumn());
      this.find('add-relation').addEventListener('click', () => this.addRelation({ targets: [] }, true));
      form.addEventListener('input', (event) => this.changed(event));
      form.addEventListener('change', (event) => {
        if (event.target.matches('[data-deb-reload]')) {
          this.reloadFields();
        }
        this.updateConditionalFields();
        this.changed(event);
      });
      // A lightswitch tells it only through jQuery.
      $(form).on('change', '.lightswitch', () => this.schedulePreview());

      // What we just drew is not a change by the user.
      Garnish.requestAnimationFrame(() => {
        if (!form.querySelector('.errors')) {
          $(form).data('initialSerializedValue', $(form).serialize());
        }
      });

      this.loadPreview();
    }

    changed(event) {
      if (!event.target.name || event.target.closest('#file, #schedule') || event.target.name === 'name') {
        return;
      }
      this.schedulePreview();
    }

    updateConditionalFields() {
      const range = this.find('range')?.value ?? '';
      this.form.querySelectorAll('[data-deb-when-range]').forEach((node) => {
        node.hidden = node.dataset.debWhenRange ? node.dataset.debWhenRange !== range : range === '';
      });

      const frequency = this.find('frequency')?.value;
      this.form.querySelectorAll('[data-deb-when-frequency]').forEach((node) => {
        node.hidden = !node.dataset.debWhenFrequency.split(' ').includes(frequency);
      });
    }

    /* Available fields */

    renderFields() {
      const list = this.find('fields');
      list.replaceChildren();
      const groups = new Map();
      this.payload.fields.forEach((field) => {
        groups.set(field.group, [...(groups.get(field.group) ?? []), field]);
      });

      groups.forEach((fields, name) => {
        const all = el('button', { type: 'button', class: 'btn small chromeless', on: { click: () => this.toggleAll(fields) } });
        list.append(
          el(
            'fieldset',
            { class: 'deb-group' },
            el('legend', { class: 'visually-hidden' }, name),
            el('div', { class: 'deb-group__header' }, el('span', { class: 'deb-group__name', 'aria-hidden': 'true' }, name), all),
            ...fields.map((field) => {
              const id = `deb-field-${this.nextKey++}`;
              const input = el('input', {
                type: 'checkbox',
                class: 'checkbox',
                id,
                'data-path': field.path,
                on: {
                  change: () => {
                    if (input.checked) {
                      this.addColumn({ path: field.path, label: field.label, settings: {} });
                    } else {
                      this.columnFor(field.path)?.remove();
                    }
                    this.columnsChanged();
                  },
                },
              });
              return el('div', { class: 'deb-group__field' }, input, el('label', { for: id, title: field.path }, field.label));
            })
          )
        );
      });

      list.append(el('p', { class: 'light deb-picker__none', hidden: true }, t('No field matches your search.')));
      this.search();
    }

    search() {
      const words = this.find('search').value.toLowerCase().split(/\s+/).filter(Boolean);
      let found = false;
      this.find('fields')
        .querySelectorAll('.deb-group')
        .forEach((group) => {
          let visible = false;
          group.querySelectorAll('.deb-group__field').forEach((node) => {
            const text = `${node.textContent} ${node.firstChild.dataset.path}`.toLowerCase();
            node.hidden = !words.every((word) => text.includes(word));
            visible ||= !node.hidden;
          });
          group.hidden = !visible;
          found ||= visible;
        });
      this.find('fields').querySelector('.deb-picker__none').hidden = found;
    }

    toggleAll(fields) {
      const missing = fields.filter((field) => !this.columnFor(field.path));
      if (missing.length) {
        missing.forEach((field) => this.addColumn({ path: field.path, label: field.label, settings: {} }));
      } else {
        fields.forEach((field) => this.columnFor(field.path).remove());
      }
      this.columnsChanged();
    }

    renderPresets() {
      this.find('presets').replaceChildren(
        ...this.payload.presets.map((preset) =>
          el(
            'button',
            {
              type: 'button',
              class: 'btn',
              title: preset.description,
              on: {
                click: () => {
                  preset.fields.forEach((field) => this.addColumn({ path: field.path, label: field.label, settings: field.settings ?? {} }));
                  this.columnsChanged();
                },
              },
            },
            preset.label
          )
        )
      );
    }

    async reloadFields() {
      try {
        const { data } = await Craft.sendActionRequest('POST', 'data-export-builder/templates/fields', { data: this.formData() });
        this.payload = data;
        this.renderFields();
        this.form.querySelectorAll('[data-deb-custom-field]').forEach((select) => this.fillCustomFields(select));
        this.columnsChanged();
        this.updateSections();
        this.redrawRules();
      } catch (error) {
        Craft.cp.displayError(errorMessage(error));
      }
    }

    /* Chosen columns */

    columns() {
      return [...this.find('columns').children];
    }

    columnFor(path) {
      return this.columns().find((column) => column.dataset.path === path);
    }

    addColumn(column) {
      if (this.columnFor(column.path)) {
        return;
      }
      const key = this.nextKey++;
      const name = (part) => `fields[${key}][${part}]`;
      const label = el('input', { type: 'text', class: 'text fullwidth', name: name('columnLabel'), value: column.label, autocomplete: 'off' });
      const options = el('div', { class: 'deb-column__settings', id: `deb-column-${key}`, hidden: true });
      const settingsButton = el('button', {
        type: 'button',
        class: 'btn chromeless small settings icon',
        'aria-expanded': 'false',
        'aria-controls': options.id,
        on: {
          click: () => {
            options.hidden = !options.hidden;
            settingsButton.setAttribute('aria-expanded', String(!options.hidden));
          },
        },
      });
      const custom = this.isCustom(column.path);
      const item = el(
        'li',
        { class: 'deb-column', 'data-path': column.path },
        el(
          'div',
          { class: 'deb-column__line' },
          el('button', { type: 'button', class: 'move icon', on: { keydown: (event) => this.moveByKey(event, item) } }),
          el('div', { class: 'deb-column__label' }, label, custom ? el('span', { class: 'light smalltext' }, t('Custom column')) : el('code', { class: 'light smalltext' }, column.path)),
          settingsButton,
          el('button', {
            type: 'button',
            class: 'delete icon',
            on: {
              click: () => {
                const next = item.nextElementSibling ?? item.previousElementSibling;
                item.remove();
                this.columnsChanged();
                (next?.querySelector('.delete') ?? this.find('search')).focus();
              },
            },
          })
        ),
        custom ? this.customText(column, name('settings')) : null,
        el('p', { class: 'warning deb-column__missing', hidden: true }, t('Not available for this choice of data. The column stays empty.')),
        options,
        el('input', { type: 'hidden', name: name('fieldPath'), value: column.path }),
        el('input', { type: 'hidden', name: name('sortOrder'), 'data-order': true })
      );
      this.fillColumnSettings(options, column, key);
      label.addEventListener('input', () => this.nameColumnButtons(item));
      this.find('columns').append(item);
      this.nameColumnButtons(item);
      this.sorter.addItems($(item));
    }

    isCustom(path) {
      return path.startsWith('custom:');
    }

    addCustomColumn() {
      const numbers = this.columns().map((column) => (this.isCustom(column.dataset.path) ? Number(column.dataset.path.slice('custom:'.length)) || 0 : 0));
      this.addColumn({ path: `custom:${Math.max(0, ...numbers) + 1}`, label: t('Custom column'), settings: {} });
      this.columnsChanged();
      const label = this.find('columns').lastElementChild.querySelector('.deb-column__label input');
      label.focus();
      label.select();
    }

    /** The text of a custom column, and a list that puts a field in it. */
    customText(column, name) {
      const input = el('input', {
        type: 'text',
        class: 'text fullwidth',
        name: `${name}[template]`,
        value: column.settings?.template ?? '',
        autocomplete: 'off',
        'data-deb-custom-text': true,
        on: { input: () => this.checkCustomText(input.closest('.deb-column')) },
      });
      // Without a name, so that it is not part of the form.
      const fields = el('select', {
        'data-deb-custom-field': true,
        on: {
          change: () => {
            input.setRangeText(`{${fields.value}}`, input.selectionStart, input.selectionEnd, 'end');
            fields.value = '';
            input.focus();
            input.dispatchEvent(new Event('input', { bubbles: true }));
          },
        },
      });

      this.fillCustomFields(fields);

      return el('div', { class: 'deb-column__custom' }, input, el('div', { class: 'select' }, fields));
    }

    fillCustomFields(select) {
      const groups = new Map();
      this.payload.fields.forEach((field) => {
        if (!groups.has(field.group)) {
          groups.set(field.group, el('optgroup', { label: field.group }));
        }
        groups.get(field.group).append(el('option', { value: field.path }, field.label));
      });
      select.replaceChildren(el('option', { value: '' }, t('Add a field…')), ...groups.values());
    }

    checkCustomText(item) {
      const available = new Set(this.payload.fields.map((field) => field.path));
      const paths = [...item.querySelector('[data-deb-custom-text]').value.matchAll(/\{([^{}]+)\}/g)].map((match) => match[1].trim());
      const unknown = [...new Set(paths)].filter((path) => !available.has(path));
      const message = item.querySelector('.deb-column__missing');
      message.hidden = !unknown.length;
      message.textContent = t('These fields do not exist for this choice of data, and stay empty: {fields}', { fields: unknown.join(', ') });
    }

    nameColumnButtons(item) {
      const path = this.isCustom(item.dataset.path) ? t('Custom column') : item.dataset.path;
      const column = item.querySelector('.deb-column__label input').value || path;
      const title = (selector, message) => {
        const button = item.querySelector(selector);
        button.title = t(message, { column });
        button.setAttribute('aria-label', button.title);
      };
      title('.move', 'Move {column}. Use the arrow keys.');
      title('.settings', 'Settings for {column}');
      title('.delete', 'Remove {column}');
      item.querySelector('.deb-column__label input').setAttribute('aria-label', t('Column name for {field}', { field: path }));
      item.querySelector('[data-deb-custom-text]')?.setAttribute('aria-label', t('Text of {column}', { column }));
      item.querySelector('[data-deb-custom-field]')?.setAttribute('aria-label', t('Field to add to {column}', { column }));
    }

    fillColumnSettings(container, column, key) {
      const type = this.payload.fields.find((field) => field.path === column.path)?.type ?? 'text';
      const custom = this.isCustom(column.path);
      const saved = column.settings ?? {};
      const id = (name) => `deb-column-${key}-${name}`;
      const name = (setting) => `fields[${key}][settings][${setting}]`;
      const field = (setting, label, input) =>
        el('div', { class: 'deb-column__setting' }, el('label', { for: id(setting) }, label), input);

      // A custom column can hold fields of every type.
      if (custom || type === 'date' || saved.dateFormat) {
        container.append(
          field('dateFormat', t('Date format'), select(name('dateFormat'), this.settings.dateFormats, saved.dateFormat ?? this.settings.dateFormats[0].value, { id: id('dateFormat') }).wrapper)
        );
      }
      if (custom || type === 'number' || saved.decimalPlaces !== undefined) {
        const choices = [{ value: '', label: t('As it is') }, ...[0, 1, 2, 3, 4, 5, 6].map((count) => ({ value: String(count), label: String(count) }))];
        container.append(field('decimalPlaces', t('Decimals'), select(name('decimalPlaces'), choices, String(saved.decimalPlaces ?? ''), { id: id('decimalPlaces') }).wrapper));
      }
      if (!['date', 'number', 'boolean'].includes(type) || saved.separator) {
        container.append(
          field(
            'separator',
            t('Between several values'),
            el('input', { type: 'text', class: 'text', size: 6, maxlength: 20, id: id('separator'), name: name('separator'), value: saved.separator ?? '', placeholder: ', ' })
          )
        );
      }
      container.append(
        el(
          'div',
          { class: 'deb-column__setting deb-column__setting--check' },
          el('input', { type: 'checkbox', class: 'checkbox', id: id('warnWhenBlank'), name: name('warnWhenBlank'), value: '1', checked: Boolean(saved.warnWhenBlank) }),
          el('label', { for: id('warnWhenBlank') }, t('Report rows where this column is empty'))
        )
      );
    }

    moveByKey(event, item) {
      const target = { ArrowUp: item.previousElementSibling, ArrowDown: item.nextElementSibling }[event.key];
      if (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') {
        return;
      }
      event.preventDefault();
      if (!target) {
        return;
      }
      target[event.key === 'ArrowUp' ? 'before' : 'after'](item);
      event.currentTarget.focus();
      this.columnsChanged();
      Craft.cp.announce(
        t('{column} is now column {position} of {total}.', {
          column: item.querySelector('.deb-column__label input').value,
          position: this.columns().indexOf(item) + 1,
          total: this.columns().length,
        })
      );
    }

    /** Brings everything that depends on the chosen columns in line. */
    columnsChanged() {
      const columns = this.columns();
      const available = new Set(this.payload.fields.map((field) => field.path));
      columns.forEach((column, index) => {
        column.querySelector('[data-order]').value = index + 1;
        if (this.isCustom(column.dataset.path)) {
          this.checkCustomText(column);
        } else {
          column.querySelector('.deb-column__missing').hidden = available.has(column.dataset.path);
        }
      });
      const chosen = new Set(columns.map((column) => column.dataset.path));
      this.find('fields')
        .querySelectorAll('.deb-group')
        .forEach((group) => {
          const inputs = [...group.querySelectorAll('[data-path]')];
          inputs.forEach((input) => {
            input.checked = chosen.has(input.dataset.path);
          });
          group.querySelector('.deb-group__header button').textContent = inputs.every((input) => input.checked) ? t('Clear all') : t('Add all');
        });
      this.find('column-count').textContent = columns.length || '';
      this.find('columns-empty').hidden = columns.length > 0;
      this.schedulePreview();
    }

    /* Conditions and relations */

    updateSections() {
      this.find('conditions-section').hidden = !this.payload.filterableFields.length && !this.find('conditions').children.length;
      this.find('relations-section').hidden = !this.payload.relationFields.length && !this.find('relations').children.length;
    }

    /** The choices in a rule depend on the section, so draw the rules again with the same values. */
    redrawRules() {
      const conditions = [...this.find('conditions').children].map((rule) => rule.read());
      const relations = [...this.find('relations').children].map((rule) => rule.read());
      this.find('conditions').replaceChildren();
      this.find('relations').replaceChildren();
      conditions.forEach((condition) => this.addCondition(condition));
      relations.forEach((relation) => this.addRelation(relation));
    }

    rule(list, focus, fieldSelect, ...parts) {
      const rule = el(
        'div',
        { class: 'deb-rule' },
        fieldSelect.wrapper,
        ...parts,
        el('button', {
          type: 'button',
          class: 'delete icon',
          title: t('Remove'),
          'aria-label': t('Remove'),
          on: {
            click: () => {
              rule.remove();
              this.schedulePreview();
              this.find(list === 'conditions' ? 'add-condition' : 'add-relation').focus();
            },
          },
        })
      );
      this.find(list).append(rule);
      if (focus) {
        fieldSelect.input.focus();
      }
      return rule;
    }

    addCondition(condition, focus = false) {
      const key = this.nextKey++;
      const name = (part) => `filters[fieldConditions][${key}][${part}]`;
      const fields = this.payload.filterableFields;
      const fieldSelect = select(name('field'), fields.map((field) => ({ value: field.handle, label: field.label })), condition.field ?? fields[0]?.handle, { 'aria-label': t('Field') });
      const rest = el('div', { class: 'deb-rule__rest' });
      let current = { operator: condition.operator, value: condition.value };

      const draw = () => {
        const field = fields.find((candidate) => candidate.handle === fieldSelect.input.value);
        const operators = field?.operators ?? [{ value: current.operator, label: current.operator }];
        const operator = select(name('operator'), operators, current.operator ?? operators[0].value, { 'aria-label': t('Comparison') });
        const value = this.valueInput(name('value'), field, current.value ?? '');
        const toggle = () => {
          value.node.hidden = ['empty', 'notEmpty'].includes(operator.input.value);
        };
        operator.input.addEventListener('change', toggle);
        toggle();
        rest.replaceChildren(operator.wrapper, value.node);
        rest.read = () => ({ operator: operator.input.value, value: value.input.value });
      };

      fieldSelect.input.addEventListener('change', () => {
        current = {};
        draw();
      });
      draw();
      this.rule('conditions', focus, fieldSelect, rest).read = () => ({ field: fieldSelect.input.value, ...rest.read() });
      // A rule without a value yet is not wrong, only unfinished.
      if (focus && rest.read().value !== '') {
        this.schedulePreview();
      }
    }

    valueInput(name, field, value) {
      const options = field?.type === 'boolean' ? [{ value: '1', label: t('Yes') }, { value: '0', label: t('No') }] : field?.options ?? [];
      if (options.length) {
        const { input, wrapper } = select(name, options, String(value), { 'aria-label': t('Value') });
        return { input, node: wrapper };
      }
      const type = { date: 'date', number: 'number' }[field?.type] ?? 'text';
      const input = el('input', { type, class: 'text', name, value, step: type === 'number' ? 'any' : null, 'aria-label': t('Value') });
      return { input, node: input };
    }

    addRelation(relation, focus = false) {
      const key = this.nextKey++;
      const fields = this.payload.relationFields;
      const fieldSelect = select(`filters[relations][${key}][field]`, fields.map((field) => ({ value: field.handle, label: field.label })), relation.field ?? fields[0]?.handle, { 'aria-label': t('Field') });
      const chosen = el('ul', { class: 'deb-rule__targets' });
      const targets = new Map();

      const add = (target) => {
        if (targets.has(target.id)) {
          return;
        }
        targets.set(target.id, target);
        const item = el(
          'li',
          {},
          el('span', {}, target.label),
          el('input', { type: 'hidden', name: `filters[relations][${key}][targetIds][]`, value: target.id }),
          el('button', {
            type: 'button',
            class: 'delete icon',
            title: t('Remove'),
            'aria-label': `${t('Remove')} ${target.label}`,
            on: {
              click: () => {
                targets.delete(target.id);
                item.remove();
                this.schedulePreview();
              },
            },
          })
        );
        chosen.append(item);
      };
      relation.targets.forEach(add);

      const choose = el(
        'button',
        {
          type: 'button',
          class: 'btn add icon dashed',
          on: {
            click: () => {
              const type = fields.find((field) => field.handle === fieldSelect.input.value)?.targetElementType;
              if (type) {
                Craft.createElementSelectorModal(type, {
                  multiSelect: true,
                  disabledElementIds: [...targets.keys()],
                  onSelect: (elements) => {
                    elements.forEach((element) => add({ id: element.id, label: element.label }));
                    this.schedulePreview();
                  },
                });
              }
            },
          },
        },
        t('Choose')
      );

      fieldSelect.input.addEventListener('change', () => {
        targets.clear();
        chosen.replaceChildren();
      });
      this.rule('relations', focus, fieldSelect, chosen, choose).read = () => ({ field: fieldSelect.input.value, targets: [...targets.values()] });
    }

    /* Preview */

    formData() {
      const data = new FormData(this.form);
      ['action', 'redirect', 'templateId'].forEach((name) => data.delete(name));
      return data;
    }

    schedulePreview() {
      clearTimeout(this.previewTimer);
      this.previewTimer = setTimeout(() => this.loadPreview(), 450);
    }

    async loadPreview() {
      clearTimeout(this.previewTimer);
      this.previewRequest?.abort();
      const status = this.find('preview-status');
      const body = this.find('preview-body');
      if (!this.columns().length) {
        body.replaceChildren();
        status.textContent = t('Choose at least one column to see a preview.');
        return;
      }

      const request = new AbortController();
      this.previewRequest = request;
      body.setAttribute('aria-busy', 'true');
      // Only say so when it takes long enough to wonder.
      const slow = setTimeout(() => (status.textContent = t('Updating…')), 400);
      try {
        const { data } = await Craft.sendActionRequest('POST', 'data-export-builder/export/preview', { data: this.formData(), signal: request.signal });
        this.showPreview(data);
      } catch (error) {
        if (request.signal.aborted) {
          return;
        }
        this.showPreview({ error: errorMessage(error) ?? t('The preview could not be loaded. Try again.') });
      } finally {
        clearTimeout(slow);
        if (this.previewRequest === request) {
          body.removeAttribute('aria-busy');
        }
      }
    }

    showPreview({ error, total, columns, rows }) {
      const status = this.find('preview-status');
      const body = this.find('preview-body');
      status.classList.toggle('error', Boolean(error));
      if (error) {
        status.textContent = error;
        body.replaceChildren();
        return;
      }
      if (rows === null) {
        status.textContent = `${t('{total, plural, =1{1 row} other{# rows}} in the file.', { total })} ${t('You need the permission to download files to see the rows.')}`;
        body.replaceChildren();
        return;
      }
      if (total === 0) {
        status.textContent = t('No rows match. Change the filters to see something here.');
        body.replaceChildren();
        return;
      }
      status.textContent =
        total > rows.length
          ? t('{total, plural, =1{1 row} other{# rows}} in the file. These are the first {shown}.', { total, shown: rows.length })
          : t('{total, plural, =1{1 row} other{# rows}} in the file.', { total });
      body.replaceChildren(
        el(
          'table',
          { class: 'data' },
          el('thead', {}, el('tr', {}, ...columns.map((column) => el('th', { scope: 'col' }, column)))),
          el('tbody', {}, ...rows.map((row) => el('tr', {}, ...row.map((value) => el('td', {}, value)))))
        )
      );
    }
  };
})();
