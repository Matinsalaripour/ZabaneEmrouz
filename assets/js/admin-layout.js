(() => {
  const shell = document.querySelector('[data-ze-admin]');
  if (!shell) return;

  const sidebar = shell.querySelector('#admin-sidebar');
  const closeDrawer = () => {
    const wasOpen = shell.classList.contains('drawer-open');
    shell.classList.remove('drawer-open');
    shell.querySelectorAll('[data-drawer-open]').forEach((button) => button.setAttribute('aria-expanded', 'false'));
    if (wasOpen) {
      const opener = shell.querySelector('.ze-mobile-menu-button');
      if (opener && getComputedStyle(opener).display !== 'none') opener.focus();
    }
  };
  shell.querySelectorAll('[data-drawer-open]').forEach((button) => {
    button.addEventListener('click', () => {
      shell.classList.add('drawer-open');
      shell.querySelectorAll('[data-drawer-open]').forEach((toggle) => toggle.setAttribute('aria-expanded', 'true'));
      const firstLink = sidebar && sidebar.querySelector('a');
      if (firstLink) firstLink.focus();
    });
  });
  shell.querySelectorAll('[data-drawer-close]').forEach((button) => button.addEventListener('click', closeDrawer));
  if (sidebar) {
    sidebar.querySelectorAll('a').forEach((link) => link.addEventListener('click', closeDrawer));
  }

  const collapseButton = shell.querySelector('[data-sidebar-toggle]');
  if (collapseButton) {
    collapseButton.addEventListener('click', () => {
      const collapsed = shell.classList.toggle('ze-sidebar-collapsed');
      collapseButton.setAttribute('aria-pressed', String(collapsed));
      collapseButton.setAttribute('aria-label', collapsed ? 'باز کردن منو' : 'جمع کردن منو');
    });
    const mobileLayout = window.matchMedia('(max-width: 760px)');
    const resetCollapseOnMobile = () => {
      if (!mobileLayout.matches) return;
      shell.classList.remove('ze-sidebar-collapsed');
      collapseButton.setAttribute('aria-pressed', 'false');
      collapseButton.setAttribute('aria-label', 'جمع کردن منو');
    };
    resetCollapseOnMobile();
    if (mobileLayout.addEventListener) mobileLayout.addEventListener('change', resetCollapseOnMobile);
    else mobileLayout.addListener(resetCollapseOnMobile);
  }

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      closeDrawer();
      shell.querySelectorAll('details[open]').forEach((details) => details.removeAttribute('open'));
    }
    if (event.key === '/' && !event.ctrlKey && !event.metaKey && !event.altKey) {
      const target = event.target;
      if (target instanceof HTMLElement && !['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName) && !target.isContentEditable) {
        const search = shell.querySelector('.ze-global-search input');
        if (search && getComputedStyle(search).display !== 'none') {
          event.preventDefault();
          search.focus();
        }
      }
    }
  });

  shell.querySelectorAll('[data-modal-open]').forEach((button) => {
    button.addEventListener('click', () => {
      const dialog = document.getElementById(button.getAttribute('data-modal-open'));
      if (dialog instanceof HTMLDialogElement) dialog.showModal();
    });
  });
  shell.querySelectorAll('[data-modal-close]').forEach((button) => {
    button.addEventListener('click', () => {
      const dialog = button.closest('dialog');
      if (dialog instanceof HTMLDialogElement) dialog.close();
    });
  });

  const toastRegion = shell.querySelector('.ze-toast-region');
  window.ZabaneAdmin = window.ZabaneAdmin || {};
  window.ZabaneAdmin.toast = (message, variant = 'success') => {
    if (!toastRegion) return;
    const allowed = ['success', 'warning', 'danger', 'info'];
    const toast = document.createElement('div');
    toast.className = `ze-toast ze-toast--${allowed.includes(variant) ? variant : 'info'}`;
    toast.setAttribute('role', variant === 'danger' ? 'alert' : 'status');
    toast.textContent = String(message);
    toastRegion.appendChild(toast);
    window.setTimeout(() => {
      toast.classList.add('is-leaving');
      window.setTimeout(() => toast.remove(), 220);
    }, 3600);
  };
})();
