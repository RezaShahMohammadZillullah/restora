(() => {
  'use strict';
  let csrf = '';
  const $ = (id) => document.getElementById(id);
  const showError = (id, message) => {
    const el = $(id);
    el.textContent = message || 'Request failed.';
    el.hidden = false;
  };
  const clearError = (id) => { $(id).hidden = true; $(id).textContent = ''; };
  async function request(action, method = 'GET', data = null) {
    const options = { method, credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
    if (method !== 'GET') {
      options.headers['Content-Type'] = 'application/json';
      options.headers['X-CSRF-Token'] = csrf;
      options.body = JSON.stringify(data || {});
    }
    const response = await fetch('/api/' + action, options);
    const payload = await response.json();
    if (!response.ok || !payload.ok) throw new Error(payload.error || 'Request failed.');
    if (payload.csrf_token) csrf = payload.csrf_token;
    return payload;
  }
  async function loadRestaurants() {
    clearError('master-list-error');
    try {
      const data = await request('master-restaurants');
      const host = $('master-restaurant-list');
      host.replaceChildren();
      if (!data.restaurants.length) {
        const p = document.createElement('p');
        p.className = 'master-muted';
        p.textContent = 'No restaurant workspaces have been registered yet.';
        host.append(p);
        return;
      }
      const table = document.createElement('table');
      table.className = 'master-table';
      const head = document.createElement('thead');
      const hr = document.createElement('tr');
      ['Restaurant', 'Subdomain', 'Active users', 'Status', 'Action'].forEach(label => {
        const th = document.createElement('th'); th.textContent = label; hr.append(th);
      });
      head.append(hr); table.append(head);
      const body = document.createElement('tbody');
      data.restaurants.forEach(item => {
        const tr = document.createElement('tr');
        const name = document.createElement('td'); name.textContent = item.name; tr.append(name);
        const domain = document.createElement('td'); domain.textContent = item.domain || 'Not mapped'; tr.append(domain);
        const users = document.createElement('td'); users.textContent = String(item.active_users); tr.append(users);
        const status = document.createElement('td'); status.className = 'master-status'; status.textContent = item.status; tr.append(status);
        const action = document.createElement('td');
        const button = document.createElement('button');
        button.className = 'master-btn secondary';
        button.type = 'button';
        button.textContent = item.status === 'active' ? 'Suspend' : 'Activate';
        button.addEventListener('click', async () => {
          button.disabled = true;
          try {
            await request('master-restaurant-status', 'POST', { restaurant_id: Number(item.id), status: item.status === 'active' ? 'suspended' : 'active' });
            await loadRestaurants();
          } catch (error) {
            showError('master-list-error', error.message);
            button.disabled = false;
          }
        });
        action.append(button); tr.append(action); body.append(tr);
      });
      table.append(body); host.append(table);
    } catch (error) { showError('master-list-error', error.message); }
  }
  function showDashboard(admin) {
    $('master-login-panel').hidden = true;
    $('master-dashboard').hidden = false;
    $('master-admin-label').textContent = 'Signed in as ' + admin.full_name + ' (' + admin.email + ')';
    loadRestaurants();
  }
  async function init() {
    try {
      const data = await request('master-me');
      showDashboard(data.admin);
    } catch (_) {
      $('master-login-panel').hidden = false;
      $('master-dashboard').hidden = true;
      try { await request('master-csrf'); } catch (error) { showError('master-login-error', error.message); }
    }
  }
  $('master-login-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    clearError('master-login-error');
    try {
      if (!csrf) await request('master-csrf');
      const data = await request('master-login', 'POST', { email: $('master-email').value, password: $('master-password').value });
      showDashboard(data.admin);
      $('master-password').value = '';
    } catch (error) { showError('master-login-error', error.message); }
  });
  $('master-create-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    clearError('master-create-error');
    const button = event.submitter;
    if (button) button.disabled = true;
    try {
      await request('master-restaurants', 'POST', {
        name: $('restaurant-name').value,
        domain: $('restaurant-domain').value,
        owner_name: $('restaurant-owner').value,
        owner_email: $('restaurant-email').value,
        owner_password: $('restaurant-password').value
      });
      $('master-create-form').reset();
      await loadRestaurants();
    } catch (error) { showError('master-create-error', error.message); }
    finally { if (button) button.disabled = false; }
  });
  $('master-refresh').addEventListener('click', loadRestaurants);
  $('master-logout').addEventListener('click', async () => {
    try { await request('master-logout', 'POST'); } catch (_) {}
    csrf = '';
    $('master-dashboard').hidden = true;
    $('master-login-panel').hidden = false;
    await init();
  });
  init();
})();
