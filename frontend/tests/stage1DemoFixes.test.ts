import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

test('Requisition Form binds the requesting-unit wire identifier to the draft payload', () => {
  const source = readFileSync(new URL('../src/workspaces/RequisitionWorkspace.tsx', import.meta.url), 'utf8');
  const picker = source.slice(source.indexOf('id="rf-unit"'), source.indexOf('placeholder="Select requesting committee / unit"'));
  assert.match(picker, /id: u\.unit_id,/);
  assert.match(picker, /onSelect=\{\(opt\) => setRequestingUnitId\(opt\?\.id/);
  assert.match(source, /requesting_unit_id: requestingUnitId\.trim\(\) \|\| null/);
});

test('Issue Handover list uses the actions projected for its server route', () => {
  const source = readFileSync(new URL('../src/workspaces/ActualIssueWorkspace.tsx', import.meta.url), 'utf8');
  const routes = readFileSync(new URL('../../backend/routes/api.php', import.meta.url), 'utf8');
  const listActions = routes.match(/ActualIssueController::class, 'index'\]\)->middleware\('stage-one\.action:([^']+)'\)/)?.[1];
  assert.ok(listActions);
  const prepareActions = source.match(/\bprepare: \[([^\]]+)\]/)?.[1].match(/'[^']+'/g);
  assert.deepEqual(prepareActions?.map((action) => action.slice(1, -1)), listActions.split(','));
  assert.match(source, /const canReadIssues = isActionPermitted\(chapterAccess, \.\.\.ISSUE_REQUIRED_ACTIONS\.prepare\)/);
  assert.doesNotMatch(source, /'issue\.read'/);
});
