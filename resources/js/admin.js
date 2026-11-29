// Admin and community-chat layouts. Livewire ships its own Alpine build via
// @livewireScripts; the components below register on alpine:init.
import './i18n';
import './theme';
import { initForms, registerForms } from './forms';
import { adminShell } from './admin/shell';
import { commandPalette } from './admin/palette';
import { adminToasts } from './admin/toasts';
import { editScreen, leaveGuard, sectionNav } from './admin/editing';
import { pagePreview } from './admin/page-preview';
import { appearanceEditor, appearancePreview } from './admin/appearance';
import { watchPlaceholders } from './admin/placeholders';
import { initShortcuts } from './admin/shortcuts';
import { listToolbar, listPopover } from './admin/list-toolbar';
import { dataTable } from './admin/data-table';
import { collapsible } from './admin/collapsible';

initForms();
initShortcuts();
// The marker and the flag's wording come from App\Constants\Placeholders (on <body>).
watchPlaceholders(document.body.dataset);

document.addEventListener('alpine:init', () => {
    registerForms(Alpine);

    Alpine.data('adminShell', adminShell);
    Alpine.data('commandPalette', commandPalette);
    Alpine.data('adminToasts', adminToasts);
    Alpine.data('editScreen', editScreen);
    Alpine.data('leaveGuard', leaveGuard);
    Alpine.data('sectionNav', sectionNav);
    Alpine.data('pagePreview', pagePreview);
    Alpine.data('appearanceEditor', appearanceEditor);
    Alpine.data('appearancePreview', appearancePreview);
    Alpine.data('listToolbar', listToolbar);
    Alpine.data('listPopover', listPopover);
    Alpine.data('dataTable', dataTable);
    Alpine.data('collapsible', collapsible);

    /*
     | Drag-and-drop reordering (native HTML5 drag events) of table rows, or of the
     | items of a grid (an album's photos). Items are moved in the DOM while dragging;
     | on drop the new id order is sent to the component: `rows` selects the items
     | (each with data-id) and `method` names the Livewire method that takes the ids.
     | Move up/down buttons remain the keyboard path.
     */
    Alpine.data('sortableRows', ({ rows = 'tr[data-id]', method = 'reorder' } = {}) => ({
        draggingId: null,
        dragged: null,
        moved: false,

        start(event, id) {
            this.draggingId = id;
            this.dragged = event.currentTarget;
            this.moved = false;
            event.dataTransfer.effectAllowed = 'move';
            try { event.dataTransfer.setData('text/plain', String(id)); } catch (e) { /* older browsers */ }
            this.dragged.classList.add('is-dragging');
        },

        over(event) {
            const target = event.currentTarget;
            if (!this.dragged || target === this.dragged || target.parentNode !== this.dragged.parentNode) return;
            const rect = target.getBoundingClientRect();
            // In a grid, items on the same line are told apart by where the pointer is across the
            // item (from the right on right-to-left pages); otherwise by how far down it is.
            const sameLine = Math.abs(rect.top - this.dragged.getBoundingClientRect().top) < rect.height / 2;
            const rtl = getComputedStyle(target.parentNode).direction === 'rtl';
            const across = event.clientX > rect.left + rect.width / 2;
            const after = sameLine ? (rtl ? !across : across) : event.clientY > rect.top + rect.height / 2;
            target.parentNode.insertBefore(this.dragged, after ? target.nextSibling : target);
            this.moved = true;
        },

        ids() {
            // $root is the element carrying x-data (the <tbody> or the list); $el would be the item
            // whose dragend handler is running, which contains no items at all.
            return Array.from(this.$root.querySelectorAll(rows)).map((row) => Number(row.dataset.id));
        },

        finish(event) {
            // Drop handler on the body; order is sent from dragend so a cancelled drag sends nothing.
        },

        end(event) {
            event.currentTarget.classList.remove('is-dragging');
            if (this.moved && this.draggingId !== null) {
                this.$wire.call(method, this.ids());
            }
            this.draggingId = null;
            this.dragged = null;
            this.moved = false;
        },
    }));
});
