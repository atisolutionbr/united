(() => {
  const form = document.querySelector('[data-manual]');
  if (!form) return;
  const rows = form.querySelector('[data-lines]');
  let next = 1;
  form.addEventListener('click', event => {
    if (event.target.closest('[data-add]') && rows.children.length < 100) {
      const row = rows.firstElementChild.cloneNode(true);
      row.querySelectorAll('input').forEach(input => {
        input.name = input.name.replace(/\[\d+\]/, '[' + next + ']');
        input.value = '';
      });
      next++;
      rows.append(row);
      row.querySelector('input').focus();
    }
    if (event.target.closest('[data-remove]') && rows.children.length > 1) event.target.closest('.row').remove();
  });
})();
