// Drag and drop of blocks (ADR-032). Each block gets a handle; dropping a
// block before or after another block of the same list submits the editor
// operation move:{path}:{index}, which the server applies like the "Move up"
// and "Move down" buttons. Those buttons stay the keyboard way to reorder,
// so the handle is for pointers only and hidden from assistive technology.

let dragged = null;

const blocksOf = (list) => [...list.children].filter((el) => el.matches('.content-block[data-block-path]'));

// The block among the dragged block's siblings that contains the element.
function siblingAt(element) {
    let block = element instanceof Element ? element.closest('.content-block') : null;
    while (block && dragged && block.parentElement !== dragged.parentElement) {
        block = block.parentElement?.closest('.content-block') ?? null;
    }
    return block;
}

function clearMarks() {
    document.querySelectorAll('.block-drop-before, .block-drop-after').forEach((el) => el.classList.remove('block-drop-before', 'block-drop-after'));
}

function placement(block, event) {
    const box = block.getBoundingClientRect();
    return event.clientY < box.top + box.height / 2 ? 'before' : 'after';
}

function enhance(block) {
    const legend = block.querySelector(':scope > legend');
    if (!legend || block.querySelector(':scope > legend > .block-drag-handle')) {
        return;
    }
    const handle = document.createElement('span');
    handle.className = 'block-drag-handle me-2';
    handle.draggable = true;
    handle.title = block.dataset.dragTitle ?? '';
    handle.setAttribute('aria-hidden', 'true');
    handle.textContent = '⠿';
    legend.prepend(handle);

    handle.addEventListener('dragstart', (event) => {
        dragged = block;
        block.classList.add('block-dragging');
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', block.dataset.blockPath);
        event.dataTransfer.setDragImage(block, 16, 16);
    });
    handle.addEventListener('dragend', () => {
        block.classList.remove('block-dragging');
        dragged = null;
        clearMarks();
    });
}

document.querySelectorAll('form[data-editor] .content-block[data-block-path]').forEach(enhance);

document.addEventListener('dragover', (event) => {
    const target = dragged ? siblingAt(event.target) : null;
    clearMarks();
    if (!target || target === dragged) {
        return;
    }
    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
    target.classList.add(`block-drop-${placement(target, event)}`);
});

document.addEventListener('drop', (event) => {
    const target = dragged ? siblingAt(event.target) : null;
    if (!target || target === dragged) {
        return;
    }
    event.preventDefault();
    const blocks = blocksOf(target.parentElement);
    const from = blocks.indexOf(dragged);
    let to = blocks.indexOf(target) + (placement(target, event) === 'after' ? 1 : 0);
    if (from < to) {
        to -= 1;
    }
    clearMarks();
    const form = dragged.closest('form');
    if (to === from || !form) {
        return;
    }
    const op = document.createElement('input');
    op.type = 'hidden';
    op.name = 'op';
    op.value = `move:${dragged.dataset.blockPath}:${to}`;
    form.append(op);
    form.requestSubmit();
});
