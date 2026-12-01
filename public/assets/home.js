'use strict';
/* Accueil : formulaire « Nouveau projet ». */

const form = $('#new-form');
$('#new-btn').onclick = () => { form.classList.remove('hidden'); form.elements.name.focus(); };
$('#new-cancel').onclick = () => form.classList.add('hidden');

form.addEventListener('submit', async e => {
  e.preventDefault();
  const btn = form.querySelector('button.primary');
  btn.disabled = true;
  try {
    const file = form.elements.template.files[0];
    if (file && file.size > 2 * 1024 * 1024) throw new Error('Fichier trop gros (2 Mo maximum).');
    const r = await api('project.create', {
      name: form.elements.name.value,
      description: form.elements.description.value,
      members: form.elements.members.value.split('\n').map(s => s.trim()).filter(Boolean),
      template: file ? await file.text() : null,
    });
    location.href = '?p=' + encodeURIComponent(r.slug);
  } catch (err) {
    toastError(err);
    btn.disabled = false;
  }
});
