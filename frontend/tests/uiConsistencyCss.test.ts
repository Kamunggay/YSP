import assert from 'node:assert/strict';
import test from 'node:test';
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const loginCss = readFileSync(new URL('../src/styles/login.css', import.meta.url), 'utf8');
const batcaveCss = readFileSync(new URL('../src/styles/batcave.css', import.meta.url), 'utf8');
const stage1Css = readFileSync(new URL('../src/styles/stage1.css', import.meta.url), 'utf8');
const srcRoot = fileURLToPath(new URL('../src', import.meta.url));

test('stylesheets contain zero invalid comma-separated rgba(var(--...), alpha) declarations', () => {
  const invalidPattern = /rgba\(\s*var\(--[^)]+\)\s*,/g;
  assert.equal(loginCss.match(invalidPattern), null);
  assert.equal(batcaveCss.match(invalidPattern), null);
  assert.equal(stage1Css.match(invalidPattern), null);
});

test('stage1.css defines all cross-stage utility and layout classes referenced in TSX', () => {
  const requiredSelectors = [
    '.workspace-stack',
    '.btn-batcave-danger',
    '.s2-split-grid',
    '.s2-stat-chip',
    '.s2-check-list',
    '.s2-check-item',
    '.s2-table-scroll',
    '.s2-audit-body',
    '.p02-callout',
  ];

  for (const selector of requiredSelectors) {
    assert.ok(stage1Css.includes(selector), `Missing CSS selector ${selector} in stage1.css`);
  }
});

test('compact action buttons reset full-width inheritance while keeping primary CTA solid ink fill', () => {
  assert.match(batcaveCss, /\.p02-compact-btn\s*\{[^}]*width:\s*auto;/s);
  assert.match(
    stage1Css,
    /\.btn-batcave-primary\.p02-compact-btn\s*\{[^}]*background-color:\s*rgb\(var\(--ink\)\);/s,
  );
});

test('all workspaces use unified Stage 1 header and shell instead of login NavFlowHeader', () => {
  const workspacesDir = join(srcRoot, 'workspaces');
  const workspaceFiles = readdirSync(workspacesDir).filter((name) => name.endsWith('Workspace.tsx'));
  assert.equal(workspaceFiles.length, 19);

  for (const name of workspaceFiles) {
    const content = readFileSync(join(workspacesDir, name), 'utf8');
    assert.ok(content.includes('p03-workspace-shell'), `${name} must use p03-workspace-shell`);
    assert.ok(
      content.includes('p03-top-header') || content.includes('WorkspaceHeaderCard'),
      `${name} must use unified Stage 1 top header`,
    );
    assert.ok(!content.includes('NavFlowHeader'), `${name} must not use login NavFlowHeader`);
  }
});

test('navigation registry and workspaces avoid cryptic internal codes and developer jargon', () => {
  const workspacesDir = join(srcRoot, 'workspaces');
  const workspaceFiles = readdirSync(workspacesDir)
    .filter((name) => name.endsWith('Workspace.tsx'))
    .map((name) => join(workspacesDir, name));

  const filesToCheck = [
    ...workspaceFiles,
    join(srcRoot, 'routing', 'workflowRegistry.ts'),
    join(srcRoot, 'components', 'S02Dashboard.tsx'),
    join(srcRoot, 'components', 'Stage2AuditPanels.tsx'),
    join(srcRoot, 'components', 'Stage2EvidenceUploader.tsx'),
    join(srcRoot, 'components', 'Stage3SharedComponents.tsx'),
    join(srcRoot, 'components', 'Stage4SharedComponents.tsx'),
  ];

  const forbiddenCopy =
    /\b(S-1[4-9]|S-20|ADR 0004|INV-09|BTH-06|GOV-06|RPT-0[57]|RSV-0[14]|Connector E|Buffer in RAM|Restore RAM|in RAM|Track 1|Track 2|X-Action-Key|escaped HTML|Print [A-Za-z]+ HTML)\b/;

  for (const filePath of filesToCheck) {
    const lines = readFileSync(filePath, 'utf8').split(/\r?\n/);
    for (let i = 0; i < lines.length; i += 1) {
      const trimmed = lines[i].trim();
      if (
        trimmed.startsWith('import ') ||
        trimmed.startsWith('//') ||
        trimmed.startsWith('/*') ||
        trimmed.startsWith('*') ||
        trimmed.includes("{'X-Action-Key'") ||
        trimmed.includes("'X-Action-Key':")
      ) {
        continue;
      }
      assert.equal(
        forbiddenCopy.test(trimmed),
        false,
        `Found forbidden UI jargon in ${filePath}:${i + 1}: ${trimmed}`,
      );
    }
  }
});

test('health checker status UI is removed across App, AuthGate, and S02Dashboard', () => {
  const files = [
    join(srcRoot, 'App.tsx'),
    join(srcRoot, 'components', 'AuthGate.tsx'),
    join(srcRoot, 'components', 'S02Dashboard.tsx'),
  ];
  const forbiddenHealth = /Chapter Status|Checking server connection|Check connection|onRetryHealth/;
  for (const filePath of files) {
    const content = readFileSync(filePath, 'utf8');
    assert.equal(
      forbiddenHealth.test(content),
      false,
      `Health checker UI should be removed from ${filePath}`,
    );
  }
});

test('persistent WorkspaceSidebar and unified BatCave alert styles are wired', () => {
  const appSource = readFileSync(join(srcRoot, 'App.tsx'), 'utf8');
  const shellSource = readFileSync(join(srcRoot, 'components', 'BatCaveShell.tsx'), 'utf8');
  assert.ok(appSource.includes('WorkspaceSidebar'), 'App.tsx must mount persistent WorkspaceSidebar');
  assert.ok(stage1Css.includes('.app-shell-layout'), 'stage1.css must define .app-shell-layout');
  assert.ok(stage1Css.includes('.batcave-alert-icon'), 'stage1.css must define .batcave-alert-icon');
  assert.ok(!shellSource.includes('headerLeftSlot'), 'BatCaveShell #app-header must stay clean and untouched');
  assert.equal(/border-left(-width)?:\s*3px/.test(batcaveCss + stage1Css), false, 'No thick 3px side color stripes');
  assert.match(batcaveCss, /\.p03-check-indicator\s*\{[^}]*color:\s*transparent;/s);
});

test('mobile navigation menu rules inside 1024px media query are not overridden by desktop defaults', () => {
  const mediaIdx = stage1Css.indexOf('@media (max-width: 1024px)');
  assert.ok(mediaIdx >= 0, 'stage1.css must define @media (max-width: 1024px)');
  const endIdx = stage1Css.indexOf('/* ==================== Grouped Workflow Guide', mediaIdx);
  assert.ok(endIdx > mediaIdx, 'stage1.css mobile media query section must end cleanly');
  const mobileBlock = stage1Css.slice(mediaIdx, endIdx);

  assert.match(mobileBlock, /\.app-shell-layout\s*\{[^}]*z-index:\s*auto;/s);
  assert.match(mobileBlock, /\.app-inline-nav-bar\.is-mobile-bar-only\s*\{\s*display:\s*flex;\s*\}/);
  assert.match(mobileBlock, /\.app-inline-menu-mobile\s*\{\s*display:\s*inline-flex\s*!important;\s*\}/);
  assert.equal(
    /\.app-inline-menu-mobile\s*\{\s*display:\s*none\b/.test(mobileBlock),
    false,
    'mobile media query must not re-hide .app-inline-menu-mobile',
  );
  assert.equal(
    /\.app-inline-nav-bar\.is-mobile-bar-only\s*\{\s*display:\s*none\b/.test(mobileBlock),
    false,
    'mobile media query must not re-hide .app-inline-nav-bar.is-mobile-bar-only',
  );
  assert.equal(
    /\.app-sidebar-desktop-collapse\s*\{\s*width:\s*28px;/.test(mobileBlock),
    false,
    'mobile media query must not re-enable .app-sidebar-desktop-collapse',
  );
});
