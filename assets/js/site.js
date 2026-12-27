(function () {
  const contactForm = document.querySelector('#contact-form');
  if (contactForm) {
    const started = contactForm.querySelector('[name="contact_started"]');
    if (started) started.value = String(Math.floor(Date.now() / 1000));
    const formStatus = new URLSearchParams(location.search).get('form');
    const statusBox = document.querySelector('.form-status');
    const messages = {
      sent: ['success', 'Thanks, your message has been sent.'],
      invalid: ['error', 'Please check the form fields and try again.'],
      spam: ['error', 'The form expired or was submitted too quickly. Please try again.'],
      rate: ['error', 'Please wait a moment before sending another message.'],
      send: ['error', 'We could not send your message. Please try again shortly.']
    };
    if (statusBox && messages[formStatus]) {
      statusBox.hidden = false;
      statusBox.classList.add(messages[formStatus][0]);
      statusBox.textContent = messages[formStatus][1];
    }
  }

  const storedTheme = localStorage.getItem('hudsonbilling-theme');
  const setTheme = (theme) => {
    document.documentElement.dataset.theme = theme;
    localStorage.setItem('hudsonbilling-theme', theme);
    const button = document.querySelector('.theme-toggle');
    if (button) {
      const dark = theme === 'dark';
      button.setAttribute('aria-label', dark ? 'Switch to light theme' : 'Switch to dark theme');
      button.setAttribute('aria-pressed', String(dark));
    }
  };
  setTheme(storedTheme || 'dark');

  document.querySelector('.theme-toggle')?.addEventListener('click', () => {
    setTheme(document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark');
  });
  document.querySelector('.menu-toggle')?.addEventListener('click', (event) => {
    const navigationMenu = document.querySelector('.nav');
    if (!navigationMenu) return;
    const open = navigationMenu.classList.toggle('open');
    event.currentTarget.setAttribute('aria-expanded', String(open));
  });
  const megaItems = [...document.querySelectorAll('.nav-item-mega')];
  const closeMega = (item) => {
    const trigger = item.querySelector('.nav-trigger');
    const panel = item.querySelector('.mega-panel');
    if (!trigger || !panel) return;
    trigger.setAttribute('aria-expanded', 'false');
    panel.hidden = true;
    item.classList.remove('mega-open');
  };
  const openMega = (item) => {
    megaItems.forEach((other) => { if (other !== item) closeMega(other); });
    const trigger = item.querySelector('.nav-trigger');
    const panel = item.querySelector('.mega-panel');
    if (!trigger || !panel) return;
    trigger.setAttribute('aria-expanded', 'true');
    panel.hidden = false;
    item.classList.add('mega-open');
  };

  megaItems.forEach((item) => {
    const trigger = item.querySelector('.nav-trigger');
    trigger?.addEventListener('click', () => {
      item.classList.contains('mega-open') ? closeMega(item) : openMega(item);
    });
  });

  document.addEventListener('click', (event) => {
    if (!event.target.closest('.nav-item-mega')) megaItems.forEach(closeMega);
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') megaItems.forEach(closeMega);
  });
  document.querySelector('.menu-toggle')?.addEventListener('click', (event) => {
    const icon = event.currentTarget.querySelector('.fa-solid');
    if (icon) {
      const open = event.currentTarget.getAttribute('aria-expanded') === 'true';
      icon.classList.toggle('fa-bars', !open);
      icon.classList.toggle('fa-xmark', open);
    }
  });

  const profilePhotoInput = document.querySelector('#profile_photo');
  const profilePositioner = document.querySelector('.profile-positioner');
  const profilePhotoPreview = document.querySelector('#profile_photo_preview');
  const profilePhotoX = document.querySelector('#profile_photo_x');
  const profilePhotoY = document.querySelector('#profile_photo_y');
  const profilePhotoNote = document.querySelector('#profile_photo_note');

  if (profilePositioner && profilePhotoPreview && profilePhotoX && profilePhotoY) {
    const clampPosition = value => Math.max(0, Math.min(100, value));
    let positionX = clampPosition(Number(profilePhotoX.value) || 50);
    let positionY = clampPosition(Number(profilePhotoY.value) || 50);
    let dragStart = null;

    const setProfilePosition = (x, y) => {
      positionX = clampPosition(x);
      positionY = clampPosition(y);
      profilePhotoX.value = String(Math.round(positionX));
      profilePhotoY.value = String(Math.round(positionY));
      const shiftX = (50 - positionX) * 0.6;
      const shiftY = (50 - positionY) * 0.6;
      profilePhotoPreview.style.setProperty('--profile-shift-x', `${shiftX}%`);
      profilePhotoPreview.style.setProperty('--profile-shift-y', `${shiftY}%`);
    };

    profilePositioner.addEventListener('pointerdown', event => {
      dragStart = { pointerX: event.clientX, pointerY: event.clientY, imageX: positionX, imageY: positionY };
      profilePositioner.setPointerCapture(event.pointerId);
      profilePositioner.classList.add('is-dragging');
      event.preventDefault();
    });

    profilePositioner.addEventListener('pointermove', event => {
      if (!dragStart) return;
      const bounds = profilePositioner.getBoundingClientRect();
      const x = dragStart.imageX - ((event.clientX - dragStart.pointerX) / bounds.width) * 160;
      const y = dragStart.imageY - ((event.clientY - dragStart.pointerY) / bounds.height) * 160;
      setProfilePosition(x, y);
    });

    const finishProfileDrag = () => {
      dragStart = null;
      profilePositioner.classList.remove('is-dragging');
    };
    profilePositioner.addEventListener('pointerup', finishProfileDrag);
    profilePositioner.addEventListener('pointercancel', finishProfileDrag);

    profilePositioner.addEventListener('keydown', event => {
      const moves = { ArrowLeft: [-4, 0], ArrowRight: [4, 0], ArrowUp: [0, -4], ArrowDown: [0, 4] };
      if (!moves[event.key]) return;
      event.preventDefault();
      setProfilePosition(positionX + moves[event.key][0], positionY + moves[event.key][1]);
    });

    profilePhotoInput?.addEventListener('change', () => {
      const file = profilePhotoInput.files?.[0];
      if (!file) return;
      profilePhotoPreview.src = URL.createObjectURL(file);
      setProfilePosition(50, 50);
      if (profilePhotoNote) profilePhotoNote.textContent = file.name;
    });
  }

})();
