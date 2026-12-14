(() => {
    'use strict';
    if (window.HetznerCloudTableControls) return;
    window.HetznerCloudTableControls = class {
        constructor(root, scroll, labels, onChange, pageSize = 10) {
            this.page = 0;
            this.labels = labels;
            const toolbar = document.createElement('div'); toolbar.className = 'oc-table-toolbar';
            const sizeLabel = document.createElement('label'); sizeLabel.className = 'oc-page-size'; sizeLabel.append(document.createTextNode(labels.showRows));
            this.size = document.createElement('select'); this.size.setAttribute('aria-label', labels.showRows);
            [5, 10, 25, 50].forEach(size => this.size.add(new Option(String(size), String(size), false, size === pageSize)));
            sizeLabel.append(this.size);
            this.search = document.createElement('input'); this.search.type = 'search'; this.search.className = 'oc-table-search';
            this.search.placeholder = labels.search; this.search.setAttribute('aria-label', labels.search);
            toolbar.append(sizeLabel, this.search); scroll.before(toolbar);
            const footer = document.createElement('div'); footer.className = 'oc-table-footer';
            this.count = document.createElement('span'); this.count.className = 'oc-table-count'; this.count.setAttribute('role', 'status');
            const nav = document.createElement('nav'); nav.className = 'oc-pagination'; nav.setAttribute('aria-label', labels.pagination);
            this.position = document.createElement('bdi'); this.position.dir = 'ltr';
            this.buttons = {};
            const icons = root.querySelector('[data-table-icons]')?.content;
            [['first', 'chevrons-left'], ['previous', 'chevron-left'], ['next', 'chevron-right'], ['last', 'chevrons-right']].forEach(([name, icon]) => {
                const button = document.createElement('button'); button.type = 'button'; button.className = 'oc-icon-button';
                button.dataset.page = name; button.title = labels[name]; button.setAttribute('aria-label', labels[name]);
                const svg = icons?.querySelector(`[data-icon="${icon}"] svg`);
                if (svg) button.append(svg.cloneNode(true)); else button.textContent = labels[name];
                button.addEventListener('click', () => {
                    this.page = name === 'first' ? 0 : name === 'last' ? this.pages - 1 : this.page + (name === 'next' ? 1 : -1);
                    onChange();
                });
                this.buttons[name] = button; nav.append(button);
                if (name === 'previous') nav.append(this.position);
            });
            footer.append(this.count, nav); scroll.after(footer);
            this.search.addEventListener('input', () => { this.page = 0; onChange(); });
            this.size.addEventListener('change', () => { this.page = 0; onChange(); });
        }

        range(total) {
            const size = Number(this.size.value);
            this.pages = Math.max(1, Math.ceil(total / size));
            this.page = Math.max(0, Math.min(this.page, this.pages - 1));
            const start = this.page * size, end = Math.min(total, start + size);
            this.count.textContent = this.labels.recordsRange.replace('{start}', total ? start + 1 : 0).replace('{end}', end).replace('{total}', total);
            this.position.textContent = `${this.page + 1} / ${this.pages}`;
            this.buttons.first.disabled = this.buttons.previous.disabled = this.page === 0;
            this.buttons.next.disabled = this.buttons.last.disabled = this.page + 1 === this.pages;
            return {start, end};
        }
    };
})();
