'use strict';
// Real Chrome, real HTTP app, disposable SQLite database; no npm dependencies.
const { spawn } = require('node:child_process');
const { mkdtempSync, mkdirSync, writeFileSync, readFileSync } = require('node:fs');
const { tmpdir } = require('node:os');
const { join } = require('node:path');
const assert = require('node:assert/strict');
const root = join(__dirname, '../..');
const temp = mkdtempSync(join(tmpdir(), 'papeterie-smoke-'));
mkdirSync(join(temp, 'sessions'));
const output = join(root, 'app/cache/browser-check');
mkdirSync(output, { recursive: true });
const port = 18347, chromePort = 19347;
const origin = `http://127.0.0.1:${port}`;
const php = spawn('C:/xampp/php/php.exe', ['-S', `127.0.0.1:${port}`, '-t', 'public', 'tests/Browser/router.php'], {
    cwd: root, windowsHide: true, stdio: 'ignore', env: { ...process.env, PAPETERIE_TEST_DATABASE: join(temp, 'test.sqlite') },
});
const chrome = spawn(process.env.CHROME_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe', [
    '--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
    `--remote-debugging-port=${chromePort}`, `--user-data-dir=${join(temp, 'chrome')}`, 'about:blank',
], { windowsHide: true, stdio: 'ignore' });
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));
let socket;
async function until(action, timeout = 12000) {
    const deadline = Date.now() + timeout;
    while (Date.now() < deadline) { try { const value = await action(); if (value) return value; } catch { } await delay(80); }
    throw new Error('Timed out waiting for browser/application.');
}
(async () => {
    const pages = await until(async () => (await fetch(`http://127.0.0.1:${chromePort}/json/list`)).json());
    await until(async () => (await fetch(origin + '/connexion')).ok);
    socket = new WebSocket(pages.find(page => page.type === 'page').webSocketDebuggerUrl);
    await new Promise((resolve, reject) => { socket.onopen = resolve; socket.onerror = reject; });
    let id = 0;
    const pending = new Map();
    const errors = [];
    socket.onmessage = event => {
        const message = JSON.parse(event.data);
        if (message.method === 'Runtime.exceptionThrown') errors.push(message.params.exceptionDetails.exception?.description || JSON.stringify(message.params.exceptionDetails));
        const task = pending.get(message.id);
        if (task) { pending.delete(message.id); message.error ? task.reject(new Error(message.error.message)) : task.resolve(message.result); }
    };
    const call = (method, params = {}) => new Promise((resolve, reject) => {
        const requestId = ++id; pending.set(requestId, { resolve, reject }); socket.send(JSON.stringify({ id: requestId, method, params }));
    });
    const evaluate = async expression => {
        const result = await call('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
        if (result.exceptionDetails) throw new Error(JSON.stringify(result.exceptionDetails));
        return result.result.value;
    };
    const ready = async path => until(async () => await evaluate(`document.readyState === 'complete' && location.pathname === ${JSON.stringify(path)}`));
    const navigate = async path => { await call('Page.navigate', { url: origin + path }); await ready(path.split('?')[0]); await delay(60); };
    await call('Page.enable'); await call('Runtime.enable');
    await call('Page.addScriptToEvaluateOnNewDocument', { source: `window.__cspViolations=[];document.addEventListener('securitypolicyviolation',e=>window.__cspViolations.push(e.violatedDirective));` });
    await navigate('/connexion');
    await evaluate(`document.querySelector('[name=email]').value='browser@example.test';document.querySelector('[name=password]').value='browser-password-123';document.querySelector('form').requestSubmit()`);
    await ready('/compte');
    assert.ok(await evaluate(`document.body.textContent.includes('Vous êtes connecté.')`));
    console.log('PASS login and success message');

    const list = '/clients?q=Client&sort=name&direction=desc&page=2';
    await navigate(list);
    const detail = await evaluate(`document.querySelector('tbody a').href`);
    assert.ok(detail.includes('return_to='), JSON.stringify({ detail, errors, context: await evaluate(`document.querySelector('main').outerHTML.slice(0,200)`), scripts: await evaluate(`[...document.scripts].map(s=>s.src)`) }));
    await navigate(detail.replace(origin, ''));
    assert.equal(await evaluate(`new URL(document.querySelector('.back-link').href).searchParams.get('page')`), '2');
    await evaluate(`history.back()`);
    await until(async () => await evaluate(`location.pathname === '/clients' && new URL(location.href).searchParams.get('page') === '2'`));
    await call('Page.reload'); await ready('/clients');
    assert.equal(await evaluate(`document.querySelector('[name=q]').value`), 'Client');
    console.log('PASS detail, browser Back, refresh and filtered list context');

    await navigate('/clients/nouveau?return_to=' + encodeURIComponent(list.slice(1)));
    await evaluate(`document.querySelector('[name=name]').value='Draft Client';document.querySelector('[name=name]').dispatchEvent(new Event('input',{bubbles:true}))`);
    await call('Page.reload'); await ready('/clients/nouveau'); await delay(80);
    assert.equal(await evaluate(`document.querySelector('[name=name]').value`), 'Draft Client');
    await evaluate(`document.querySelector('main form').requestSubmit()`); await ready('/clients');
    assert.equal(await evaluate(`new URL(location.href).searchParams.get('page')`), '2');
    assert.ok(await evaluate(`document.body.textContent.includes('Client enregistré.')`));
    console.log('PASS draft refresh, POST redirect and success message');

    await navigate('/commandes/nouvelle');
    await evaluate(`document.querySelector('#add-line').click();document.querySelector('[name=client_id]').value='1';const s=document.querySelectorAll('.product-select');s[0].value='1';s[1].value='2';document.querySelector('[name="lines[0][quantity]"]').value='2';document.querySelector('#order-form').dispatchEvent(new Event('input',{bubbles:true}))`);
    await call('Page.reload'); await ready('/commandes/nouvelle'); await delay(80);
    assert.equal(await evaluate(`document.querySelectorAll('.order-line').length`), 2, JSON.stringify({ storage: await evaluate(`Object.assign({}, sessionStorage)`), errors }));
    assert.equal(await evaluate(`document.querySelector('[name="lines[0][quantity]"]').value`), '2');
    await evaluate(`document.querySelector('#order-form').requestSubmit(document.querySelector('[name=action][value=save]'))`);
    await until(async () => await evaluate(`location.pathname.startsWith('/commandes/') && !location.pathname.endsWith('/nouvelle') && document.readyState === 'complete'`)).catch(async error => {
        throw new Error(error.message + JSON.stringify(await evaluate(`({url:location.href,body:document.body.innerText,inputs:[...document.querySelectorAll('main input,main select')].map(e=>[e.name,e.value])})`)));
    });
    assert.ok(await evaluate(`document.body.textContent.includes('Commande enregistrée avec succès.')`));
    console.log('PASS two-line order, draft restoration and creation');
    await evaluate(`document.querySelector('form:has([name=status][value=validated])').requestSubmit()`);
    await until(async () => await evaluate(`document.body.textContent.includes('Statut mis à jour : Validée.')`));
    assert.ok(await evaluate(`document.body.textContent.includes('Historique des statuts') && document.body.textContent.includes('Création')`));
    console.log('PASS order transition and chronological status history');

    const pagesToCheck = ['/', '/?period=30d', '/clients', '/clients/1', '/clients/1/modifier', '/produits', '/produits/1', '/produits/1/modifier', '/commandes', '/commandes/1', '/commandes/nouvelle', '/compte', '/archives', '/admin/journal', '/admin/utilisateurs'];
    for (const width of [320, 375, 768, 1280]) {
        await call('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 600 });
        for (const path of pagesToCheck) {
            await navigate(path);
            const sizes = await evaluate(`({inner:innerWidth, width:document.documentElement.scrollWidth})`);
            assert.ok(sizes.width <= width + 1 && sizes.inner <= width + 1, `${width}px ${path}: overflow ${JSON.stringify(sizes)} ` + JSON.stringify(await evaluate(`[...document.querySelectorAll('main *, .app-workspace')].filter(e=>e.getBoundingClientRect().right>${width}+1).slice(0,18).map(e=>({tag:e.tagName,cls:e.className,w:e.clientWidth,display:getComputedStyle(e).display,min:getComputedStyle(e).minWidth}))`)));
            assert.ok(await evaluate(`!!document.querySelector('[aria-label="Fil d’Ariane"]')`), path + ' breadcrumbs');
            if (path.startsWith('/?') || path === '/') {
                assert.ok(await evaluate(`!!document.querySelector('.dashboard-metrics') && !!document.querySelector('svg .dashboard-bar')`));
                assert.ok(await evaluate(`[...document.querySelectorAll('svg .dashboard-bar')].every(bar=>bar.height.baseVal.value>=2 && bar.height.baseVal.value<=120 && getComputedStyle(bar).fill!=='none')`));
                assert.deepEqual(await evaluate(`window.__cspViolations`), [], 'Dashboard CSP');
            }
        }
        if (width === 375 || width === 1280) {
            await navigate('/?period=7d');
            const dashboardShot = await call('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true });
            writeFileSync(join(output, `dashboard-${width}.png`), Buffer.from(dashboardShot.data, 'base64'));
            await navigate('/commandes/nouvelle');
            const shot = await call('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true });
            writeFileSync(join(output, `orders-${width}.png`), Buffer.from(shot.data, 'base64'));
        }
        console.log(`PASS ${pagesToCheck.length} pages at ${width}px (no page overflow)`);
    }
    await navigate('/__test/error');
    const errorText = await evaluate('document.body.textContent');
    assert.ok(errorText.includes('Nous n’avons pas pu terminer cette action'));
    assert.ok(!errorText.includes('PRIVATE') && !errorText.includes('password_hash'));
    await navigate('/archives?type=categories&etat=archives');
    assert.ok(await evaluate(`document.body.textContent.includes('Choisissez un autre type de données')`));
    await navigate('/compte');
    await evaluate(`document.querySelector('form[action="/deconnexion"]').requestSubmit()`);
    await ready('/connexion');
    assert.ok(await evaluate(`document.body.textContent.includes('Vous êtes déconnecté.')`));
    for (const width of [320, 375]) {
        await call('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: true });
        for (const path of ['/connexion', '/inscription']) {
            await navigate(path);
            assert.ok(await evaluate(`document.documentElement.scrollWidth <= innerWidth + 1`), `${width}px ${path}`);
        }
    }
    console.log('PASS archive empty instructions, logout notice and mobile guest forms');
    await navigate('/inscription');
    await evaluate(`document.querySelector('[name=name]').value='Email Test';document.querySelector('[name=email]').value='verify@example.test';document.querySelector('[name=password]').value='verification-pass-123';document.querySelector('[name=password_confirmation]').value='verification-pass-123';document.querySelector('form[action="/inscription"]').requestSubmit()`);
    await ready('/inscription/terminee');
    let message = JSON.parse(readFileSync(join(temp, 'email-verification.json'), 'utf8'));
    assert.equal(message.destinataire, 'verify@example.test');
    const originalLink = new URL(message.lien).pathname;
    await navigate('/connexion');
    await evaluate(`document.querySelector('[name=email]').value='verify@example.test';document.querySelector('[name=password]').value='verification-pass-123';document.querySelector('form[action="/connexion"]').requestSubmit()`);
    await ready('/email/verification');
    await call('Page.navigate', { url: origin + '/clients' });
    await ready('/email/verification');
    await navigate('/');
    assert.ok(await evaluate(`document.body.textContent.includes('Vérifier mon adresse') && !document.querySelector('.order-list-table') && !document.querySelector('.dashboard-metrics')`));
    await navigate('/email/verification');
    await evaluate(`document.querySelector('form[action="/email/renvoyer"]').requestSubmit()`);
    await ready('/email/verification');
    await until(async () => JSON.parse(readFileSync(join(temp, 'email-verification.json'), 'utf8')).lien !== message.lien);
    message = JSON.parse(readFileSync(join(temp, 'email-verification.json'), 'utf8'));
    await navigate(originalLink);
    assert.ok(await evaluate(`document.body.textContent.includes('invalide ou a expiré')`));
    const verificationPath = new URL(message.lien).pathname;
    await navigate(verificationPath);
    await evaluate(`document.querySelector('form[action^="/email/confirmer/"]').requestSubmit()`);
    await until(async () => await evaluate(`document.body.textContent.includes('Votre adresse e-mail est vérifiée')`));
    await navigate('/clients');
    await navigate('/compte');
    await evaluate(`document.querySelector('#profile-email').value='changed@example.test';document.querySelector('#profile-current-password').value='verification-pass-123';document.querySelector('form[action="/compte"]').requestSubmit()`);
    await ready('/compte');
    await until(async () => await evaluate(`document.body.textContent.includes('Adresse en attente : changed@example.test')`));
    assert.equal(await evaluate(`document.querySelector('#profile-email').value`), 'verify@example.test');
    message = JSON.parse(readFileSync(join(temp, 'email-verification.json'), 'utf8'));
    assert.equal(message.destinataire, 'changed@example.test');
    assert.equal(JSON.parse(readFileSync(join(temp, 'email-changement-adresse.json'), 'utf8')).destinataire, 'verify@example.test');
    await navigate(new URL(message.lien).pathname);
    await evaluate(`document.querySelector('form[action^="/email/confirmer/"]').requestSubmit()`);
    await until(async () => await evaluate(`document.body.textContent.includes('Votre adresse e-mail est vérifiée')`));
    await navigate('/compte');
    assert.equal(await evaluate(`document.querySelector('#profile-email').value`), 'changed@example.test');
    console.log('PASS registration, blocked business access, resend, single-use confirmation and pending email change');
    await navigate('/');
    assert.ok(await evaluate(`!!document.querySelector('.order-list-table') && !document.querySelector('.dashboard-metrics') && !document.querySelector('.dashboard-charts')`));
    console.log('PASS dashboard respects email verification, seller permissions and CSP');
    await evaluate(`document.querySelector('form[action="/deconnexion"]').requestSubmit()`);
    await ready('/connexion');
    assert.equal(await evaluate(`(async()=>{const csrf=document.querySelector('[name=csrf_token]').value;return (await fetch('/connexion',{method:'POST',body:new URLSearchParams({email:'browser@example.test',password:'wrong-password-123',csrf_token:csrf})})).status})()`), 422);
    await evaluate(`document.querySelector('[name=email]').value='browser@example.test';document.querySelector('[name=password]').value='browser-password-123';document.querySelector('form[action="/connexion"]').requestSubmit()`);
    await ready('/compte');
    await navigate('/admin/journal?action=login_failed&user_id=1');
    assert.ok(await evaluate(`document.querySelector('tbody').textContent.includes('Connexion échouée')`));
    await navigate('/admin/utilisateurs');
    await evaluate(`const f=document.querySelector('form[action="/admin/utilisateurs/2/role"]');f.querySelector('[name=role]').value='manager';f.requestSubmit()`);
    await ready('/admin/journal');
    assert.ok(await evaluate(`document.querySelector('tbody').textContent.includes('Changement de rôle')`));
    await evaluate(`document.querySelector('form[action="/deconnexion"]').requestSubmit()`);
    await ready('/connexion');
    await evaluate(`document.querySelector('[name=email]').value='changed@example.test';document.querySelector('[name=password]').value='verification-pass-123';document.querySelector('form[action="/connexion"]').requestSubmit()`);
    await ready('/compte');
    assert.equal(await evaluate(`(async()=> (await fetch('/admin/journal')).status)()`), 403);
    console.log('PASS failed-login audit, admin journal, role-change audit and manager denied journal access');
    assert.equal(errors.length, 0, errors.join('\n'));
    console.log('PASS generic 500 page, no technical details and no JavaScript exceptions');
    console.log('Screenshots: app/cache/browser-check/orders-{375,1280}.png');
})().catch(error => { console.error(error); process.exitCode = 1; }).finally(() => {
    if (socket) socket.close(); chrome.kill(); php.kill();
});
