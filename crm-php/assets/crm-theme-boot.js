try {
  if (localStorage.getItem('crm_dark') === '1') {
    document.documentElement.classList.add('crm-dark');
  }
} catch (e) {}
