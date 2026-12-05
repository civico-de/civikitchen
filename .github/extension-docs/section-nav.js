// The theme handles keyboard input on section arrows, but leaves them unnamed.
for (const toggle of document.querySelectorAll('.md-nav__container > label[for]')) {
  const sectionLink = toggle.previousElementSibling;
  const checkbox = toggle.control;
  const section = checkbox.parentElement.querySelector(':scope > nav');
  sectionLink.id = checkbox.id + '_link';
  section.id = checkbox.id + '_children';
  section.setAttribute('aria-labelledby', sectionLink.id);
  toggle.setAttribute('role', 'button');
  toggle.setAttribute('aria-labelledby', sectionLink.id);
  toggle.setAttribute('aria-controls', section.id);
  const sync = () => toggle.setAttribute('aria-expanded', String(checkbox.checked));
  checkbox.addEventListener('change', sync);
  sync();
}
