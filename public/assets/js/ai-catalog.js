(function () {
    'use strict';

    const catalogue = document.querySelector('.ai-catalog');
    if (!catalogue) {
        return;
    }

    // Add/remove schema links without changing the names of existing form fields.
    const linkEditor = catalogue.querySelector('[data-link-editor]');
    if (linkEditor) {
        const rows = linkEditor.querySelector('[data-link-rows]');
        const template = linkEditor.querySelector('template');
        let nextIndex = rows.querySelectorAll('[data-link-row]').length;

        linkEditor.querySelector('[data-add-link]').addEventListener('click', function () {
            const fragment = template.content.cloneNode(true);
            fragment.querySelectorAll('[name], [id], [for]').forEach(function (element) {
                ['name', 'id', 'for'].forEach(function (attribute) {
                    if (element.hasAttribute(attribute)) {
                        element.setAttribute(attribute, element.getAttribute(attribute).replaceAll('__INDEX__', String(nextIndex)));
                    }
                });
            });
            nextIndex += 1;
            rows.appendChild(fragment);
            rows.lastElementChild.querySelector('select').focus();
        });

        linkEditor.addEventListener('click', function (event) {
            const button = event.target.closest('[data-remove-link]');
            if (button) {
                button.closest('[data-link-row]').remove();
            }
        });
    }

    catalogue.querySelectorAll('[data-character-count]').forEach(function (textarea) {
        const counter = document.getElementById(textarea.dataset.characterCount);
        function updateCount() {
            counter.textContent = textarea.value.length.toLocaleString('vi-VN') + ' ký tự';
        }
        textarea.addEventListener('input', updateCount);
        updateCount();
    });

    catalogue.querySelectorAll('[data-check-json]').forEach(function (button) {
        const input = document.getElementById(button.dataset.checkJson);
        const result = document.getElementById(button.dataset.result);
        input.addEventListener('input', function () {
            result.textContent = '';
        });
        button.addEventListener('click', function () {
            try {
                const value = JSON.parse(input.value);
                if (value === null || typeof value !== 'object' || Array.isArray(value)) {
                    throw new Error('JSON Schema phải là một object, không phải mảng hoặc giá trị đơn.');
                }
                result.textContent = 'JSON hợp lệ về cú pháp. Chưa đánh giá khả năng tương thích với code.';
                result.className = 'small text-success mt-2';
            } catch (error) {
                result.textContent = 'Lỗi JSON: ' + error.message;
                result.className = 'small text-danger mt-2';
            }
        });
    });

    const deleteForm = catalogue.querySelector('[data-schema-delete-form]');
    if (deleteForm) {
        const boxes = Array.from(deleteForm.querySelectorAll('input[name="ids[]"]:not(:disabled)'));
        const selectAll = deleteForm.querySelector('[data-select-all]');
        const deleteButton = deleteForm.querySelector('[data-delete-selected]');
        const count = deleteForm.querySelector('[data-selected-count]');

        function updateSelection() {
            const selected = boxes.filter(function (box) { return box.checked; }).length;
            count.textContent = String(selected);
            deleteButton.disabled = selected === 0;
            selectAll.checked = boxes.length > 0 && selected === boxes.length;
            selectAll.indeterminate = selected > 0 && selected < boxes.length;
        }

        selectAll.addEventListener('change', function () {
            boxes.forEach(function (box) { box.checked = selectAll.checked; });
            updateSelection();
        });
        boxes.forEach(function (box) { box.addEventListener('change', updateSelection); });
        window.addEventListener('pageshow', updateSelection);
        updateSelection();
    }
}());
