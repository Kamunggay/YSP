// Run with a local Vite dev server and Playwright available to Node (including through NODE_PATH).
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const { chromium } = createRequire(import.meta.url)('playwright');
const browser = await chromium.launch({ executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE });
const page = await browser.newPage({ timezoneId: 'Asia/Manila' });
page.setDefaultTimeout(15_000);
const origin = process.env.OPENING_BROWSER_URL ?? 'http://127.0.0.1:5173';
const actions = ['ipc.read','ipc.count','ipc.draft','ipc.authorize','opening_rm.read','opening_rm.prepare','opening_rm.post','evidence.read','candidates.read'];
const access = { chapter_id: 'a', actions: actions.map(action => ({ action, state: 'allowed' })) };
const lines = ['usable','damaged','rejected'].map((condition, index) => ({
  line_id: 'line-' + index, variant_id: 'variant', item_id: 'item', location_id: 'location',
  historical_variant_label: 'Rehearsal Kit', counted_quantity: ['12','2','1'][index], condition,
}));
const ipc = { id: 'ipc', reference: 'IPC-01', state: 'draft', revision: 1, material_version: 4, material: { count_team: [], lines } };
const rm = { id: 'rm', ipc_id: ipc.id, reference: 'RM-01', state: 'draft', revision: 1, material_version: 2 };
const unrelatedIpc = { ...ipc, id: 'other', reference: 'IPC-Other', material_version: 17, material: { count_team: [], lines: [] } };
const counts = [];
const authorization = [];
const uploads = [];
let forceStale = true;
let acceptedKey;
let acceptedBody;
let attempts = 0;
let failure;
page.on('pageerror', error => { failure = error; });
await page.route(origin + '/ticket02-browser', route => route.fulfill({
  contentType: 'text/html',
  body: `<div id="root"></div><script type="module">
    import RefreshRuntime from '/@react-refresh';
    RefreshRuntime.injectIntoGlobalHook(window);
    window.$RefreshReg$ = () => {};
    window.$RefreshSig$ = () => (type) => type;
    window.__vite_plugin_react_preamble_installed__ = true;
    const {createElement, useState} = (await import('/node_modules/.vite/deps/react.js')).default;
    const {createRoot} = (await import('/node_modules/.vite/deps/react-dom_client.js')).default;
    const {OpeningBaselineWorkspace} = await import('/src/workspaces/OpeningBaselineWorkspace.tsx');
    function Fixture() {
      const [notices, setNotices] = useState({});
      window.notifyOpeningRmChanged = () => setNotices({ 'stage1.opening-rm.changed.v1': 1 });
      return createElement(OpeningBaselineWorkspace, {
        userId: 'counter', chapterId: 'a', refreshSignal: 0, realtimeStatus: 'connected', notices, chapterAccess: ${JSON.stringify(access)}
      });
    }
    createRoot(document.getElementById('root')).render(createElement(Fixture));
  </script>`,
}));
await page.route('**/api/v1/**', async route => {
  const request = route.request();
  const path = new URL(request.url()).pathname.split('/').slice(5).join('/');
  const send = (data, status = 200, headers) => route.fulfill({ status, headers, json: { data } });
  const mutation = (record, headers) => send({ record }, 200, headers);
  try {
    if (request.url().endsWith('/auth/csrf')) return send(null, 204);
    if (request.method() === 'GET') {
      if (path === 'ipcs/ipc/print') {
        return route.fulfill({ contentType: 'text/html', body: '<table><tr><td data-location-id="location">Stockroom A</td></tr></table>' });
      }
      const responses = {
        ipcs: [ipc, unrelatedIpc], 'ipcs/ipc': ipc, 'opening-rms': [rm], 'opening-rms/rm': rm,
        'catalogue/items': [{ id: 'item', description: 'Rehearsal Kit' }],
        'catalogue/variants': [{ id: 'variant', label: 'Standard' }],
        'catalogue/locations': [{ id: 'location', name: 'Stockroom A' }],
        'candidates/officers': [{ user_id: 'technical', display_name: 'Technical Officer', public_id: 'T01' }],
      };
      return send(responses[path] ?? []);
    }
    if (path === 'evidence') {
      const raw = request.postData();
      const recordId = raw.match(/name="record_id"\r\n\r\n(\w+)/)?.[1];
      assert.match(raw, /name="purpose"\r\n\r\nopening_receipt/);
      uploads.push(recordId);
      return send({ evidence_id: recordId + '-paper', version_id: recordId + '-version',
        attachments: [{ attachment_id: recordId + '-scan', sha256: 'f'.repeat(64), media_type: 'application/pdf' }] }, 201);
    }
    const body = request.postDataJSON();
    switch (path) {
      case 'ipcs/ipc/my-count':
        if (forceStale) {
          forceStale = false;
          ipc.revision++;
          return route.fulfill({ status: 409, json: { error: { code: 'version_conflict', message: 'IPC revision is stale.' } } });
        }
        assert.equal(body.expected_revision, ipc.revision);
        assert.equal(body.material_version, 4);
        assert.equal(body.counted_at, '2026-12-09T02:09:00.000000Z');
        counts.push(...body.entries);
        ipc.revision++;
        return mutation(ipc);
      case 'ipcs/ipc/submit':
        assert.equal(body.signed_ipc.evidence_id, 'ipc-paper');
        assert.equal(body.expected_revision, ipc.revision++);
        return mutation(ipc);
      case 'ipcs/ipc/authorizations':
        assert.equal(body.expected_revision, ipc.revision++);
        authorization.push(body.duty);
        return mutation(ipc);
      case 'opening-rms/rm':
        assert.equal(body.material.ipc_material_version, 4);
        assert.deepEqual(body.material.lines.map(line => line.ipc_line_id), lines.map(line => line.line_id));
        rm.revision++;
        return mutation(rm);
      case 'opening-rms/rm/inspection':
        assert.equal(body.technical_representative_id, 'technical');
        assert.equal(body.ipc_material_version, 4);
        rm.snapshot_sha256 = 'a'.repeat(64);
        rm.revision++;
        return mutation(rm);
      case 'opening-rms/rm/evidence-match':
        assert.equal(body.bytes.evidence_id, 'rm-paper');
        assert.equal(body.snapshot_sha256, rm.snapshot_sha256);
        rm.acknowledgment = { acknowledgment_id: 'saved-ack' };
        rm.revision++;
        return mutation(rm);
      case 'opening-rms/rm/post':
        assert.equal(body.acknowledgment_id, 'saved-ack');
        const key = request.headers()['x-action-key'];
        attempts++;
        if (attempts === 1) {
          acceptedKey = key;
          acceptedBody = body;
          rm.revision++;
          rm.state = 'posted';
          return route.abort();
        }
        assert.equal(key, acceptedKey);
        assert.deepEqual(body, acceptedBody);
        rm.state = 'posted';
        return mutation(rm, { 'X-Action-Replayed': 'true' });
      default:
        throw new Error('Unexpected mutation ' + path);
    }
  } catch (error) {
    failure = error;
    return route.abort();
  }
});

try {
  await page.goto(origin + '/ticket02-browser');
  const step = page.getByLabel('Workflow Step');
  const submit = page.getByRole('button', { name: 'Submit Opening Action' });
  const waitForText = text => page.getByText(text, { exact: false }).first().waitFor();
  const upload = async () => {
    await page.getByLabel('Upload Signed Scan (PDF / Image)').setInputFiles({
      name: 'signed.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4'),
    });
    await page.getByRole('button', { name: 'Upload & Attach' }).click();
  };

  await step.selectOption('saveCount');
  await page.getByLabel(/Date & Time Counted.*Asia\/Manila/).fill('2026-12-09T10:09');
  await page.getByLabel('Count line', { exact: true }).first().selectOption({ label: 'Rehearsal Kit / Stockroom A / usable' });
  await page.getByLabel('Quantity', { exact: true }).first().fill('12');
  for (const [index, quantity] of [[1, '2'], [2, '1']]) {
    await page.getByRole('button', { name: '+ Entry' }).click();
    await page.getByLabel('Count line', { exact: true }).nth(index).selectOption('line-' + index);
    await page.getByLabel('Quantity', { exact: true }).nth(index).fill(quantity);
  }
  await submit.click();
  await page.getByRole('button', { name: 'Review current record' }).click();
  await waitForText('IPC-01 (version 4)');
  assert.equal(await page.getByLabel('Quantity', { exact: true }).first().inputValue(), '12');
  await submit.click();
  await waitForText('Physical count quantities saved');
  await step.selectOption('submitIpc');
  await upload();
  await submit.click();
  await waitForText('Opening inventory count submitted');
  await step.selectOption('authorizeIpc');
  await submit.click();
  await waitForText('Opening inventory count authorized');
  await page.locator('select').filter({ has: page.getByRole('option', { name: 'Finance Officer', exact: true }) }).selectOption('FINANCE');
  await Promise.all([page.waitForResponse(response => response.url().endsWith('/ipcs?limit=25')), submit.click()]);
  await page.getByLabel(/Selected Count Form/).selectOption('other');
  await step.selectOption('replaceRm');
  await page.getByLabel('Reason for Edit').fill('Review linked quantities.');
  await submit.click();
  await waitForText('Opening receipt memo updated');
  await step.selectOption('inspectRm');
  await page.getByLabel('Technical representative', { exact: true }).selectOption('technical');
  await page.getByLabel('Inspection Notes', { exact: true }).fill('Inspected against the linked count.');
  await submit.click();
  await waitForText('Physical inspection recorded');
  await step.selectOption('matchRm');
  await upload();
  await submit.click();
  await waitForText('Signed paper receipt matched');
  await step.selectOption('postRm');
  await submit.click();
  await waitForText('Failed to fetch');
  await page.evaluate(() => window.notifyOpeningRmChanged());
  await page.getByRole('option', { name: /RM-01.*posted/ }).waitFor({ state: 'attached' });
  await submit.click();
  await waitForText('Opening stock balances posted');
  assert.deepEqual(counts.map(entry => [entry.condition, entry.quantity]), [['usable','12'],['damaged','2'],['rejected','1']]);
  assert.deepEqual(authorization, ['CHAPTER_HEAD','FINANCE']);
  assert.deepEqual(uploads, ['ipc','rm']);
  assert.equal(attempts, 2);
  if (failure) throw failure;
  console.log('PASS browser count, stale review, dual authorization, technical representative, separate evidence targets, and posting replay');
} catch (error) {
  console.error(failure ?? error);
  console.error((await page.locator('body').innerText()).slice(-1800));
  process.exitCode = 1;
} finally {
  await browser.close();
}
