(function () {
  'use strict';

  var cfg = window.wdgWebpAdmin || {};
  var i18n = cfg.i18n || {};
  var box = document.getElementById('wdg-webp-status');
  if (!box) {
    return;
  }

  // Confirm before destructive rollback submission.
  document.querySelectorAll('.wdg-webp-btn-rollback').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      if (!window.confirm(i18n.rollbackConfirm || 'Restore recorded WebP database changes?')) {
        e.preventDefault();
      }
    });
  });

  function el(tag, className, text, parent) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== null && text !== undefined) node.textContent = String(text);
    if (parent) parent.appendChild(node);
    return node;
  }

  function formatMb(bytes) {
    return (Number(bytes || 0) / 1048576).toFixed(1) + ' MB';
  }

  function render(s) {
    box.replaceChildren();
    var counts = {};
    (s.jobs || []).forEach(function (row) {
      counts[row.status] = Number(row.count || 0);
    });

    var done = (counts.done || 0) + (counts.done_warning || 0);
    var pending = (counts.pending || 0) + (counts.working || 0);
    var notes =
      (counts.missing || 0) +
      (counts.error || 0) +
      (counts.skipped || 0) +
      (counts.conflict || 0) +
      (counts.done_warning || 0);
    var files = s.files || {};
    var oldBytes = Number(files.original_bytes || 0);
    var newBytes = Number(files.webp_bytes || 0);
    var pctSaved = oldBytes > 0 ? Math.round((1 - newBytes / oldBytes) * 100) : 0;
    var scanning = s.scan && s.scan.done === false;
    var refsRunning = s.references_dirty || (s.references && s.references.done === false);

    var headline = s.rollback
      ? i18n.stateRollback || 'Rollback in progress…'
      : s.paused
        ? i18n.statePaused || 'Paused'
        : scanning
          ? i18n.stateScanning || 'Scanning Media Library…'
          : pending > 0
            ? i18n.stateProcessing || 'Converting images…'
            : refsRunning
              ? i18n.stateReferences || 'Updating database references…'
              : !s.full_scan_started
                ? i18n.stateNotStarted || 'Queue empty — full scan not started yet'
                : notes > 0
                  ? i18n.stateDoneWarn || 'Completed with notices'
                  : i18n.stateDone || 'All caught up';

    el('h3', '', headline, box);

    if (!s.full_scan_started) {
      el('p', 'description', i18n.notStartedHint || '', box);
    }

    var totalJobs = done + pending + (counts.missing || 0) + (counts.error || 0) + (counts.skipped || 0) + (counts.conflict || 0);
    if (totalJobs > 0) {
      var doneTotal = totalJobs - pending;
      var pct = Math.min(100, Math.round((doneTotal / totalJobs) * 100));
      var pw = el('div', 'wdg-webp-progwrap', null, box);
      var pb = el('div', 'wdg-webp-progbar', null, pw);
      pb.style.width = pct + '%';
    }

    var kpis = el('div', 'wdg-webp-kpis', null, box);

    var k1 = el('div', 'wdg-webp-kpi', null, kpis);
    el('span', 'wdg-webp-kpi-label', i18n.convertedFiles || 'Converted Files', k1);
    el('strong', 'wdg-webp-kpi-val', String(Number(files.converted || 0)), k1);
    el('span', 'wdg-webp-kpi-sub', (i18n.jobsCompleted || 'Completed jobs:') + ' ' + done, k1);

    var k2 = el('div', 'wdg-webp-kpi', null, kpis);
    el('span', 'wdg-webp-kpi-label', i18n.payloadSaved || 'Image Payload Saved', k2);
    el('strong', 'wdg-webp-kpi-val', oldBytes > 0 ? pctSaved + '% ' + (i18n.smallerLabel || 'smaller') : '0%', k2);
    el('span', 'wdg-webp-kpi-sub', formatMb(oldBytes) + ' → ' + formatMb(newBytes), k2);

    var k3 = el('div', 'wdg-webp-kpi', null, kpis);
    el('span', 'wdg-webp-kpi-label', i18n.pendingQueue || 'Pending Queue', k3);
    el('strong', 'wdg-webp-kpi-val', String(pending), k3);
    el('span', 'wdg-webp-kpi-sub', (i18n.refsUpdated || 'DB fields updated:') + ' ' + Number((s.references && s.references.changes) || 0), k3);

    var k4 = el('div', 'wdg-webp-kpi', null, kpis);
    el('span', 'wdg-webp-kpi-label', i18n.noticesCount || 'Skipped / Notices', k4);
    el('strong', 'wdg-webp-kpi-val', String(notes), k4);
    var brk = (i18n.breakdown || 'Missing: %1$d · Errors: %2$d · Skipped: %3$d · Conflicts: %4$d')
      .replace('%1$d', String(counts.missing || 0))
      .replace('%2$d', String(counts.error || 0))
      .replace('%3$d', String(counts.skipped || 0))
      .replace('%4$d', String(counts.conflict || 0));
    el('span', 'wdg-webp-kpi-sub', brk, k4);

    el('p', 'description', i18n.originalsNote || '', box);

    if (s.last_error) {
      el('p', '', (i18n.lastError || 'Last error:') + ' ' + s.last_error, box);
    }

    if (Array.isArray(s.recent_reports) && s.recent_reports.length) {
      el('h4', '', i18n.recentNotices || 'Recent Notices', box);
      var table = el('table', 'widefat striped', null, box);
      var tbody = el('tbody', '', null, table);
      var statusLabels = i18n.statuses || {};
      s.recent_reports.forEach(function (r) {
        var tr = el('tr', '', null, tbody);
        var label = r.attachment_id
          ? (i18n.attachmentLabel || 'Attachment #%d').replace('%d', String(r.attachment_id))
          : i18n.fileLabel || 'File';
        el('td', '', label, tr);
        var statusKey = String(r.status || '');
        var statusTd = el('td', '', null, tr);
        el(
          'span',
          'wdg-webp-badge wdg-webp-badge-' + statusKey.replace(/[^a-z0-9_-]/gi, ''),
          statusLabels[statusKey] || statusKey,
          statusTd
        );
        el('td', '', r.message || '', tr);
      });
    }

    return scanning || pending > 0 || refsRunning || Boolean(s.rollback);
  }

  var activeWork = render(cfg.initial || {});
  var failures = 0;
  var errorNotice = null;

  async function poll() {
    try {
      var body = new URLSearchParams({
        action: 'wdg_webp_tick',
        _ajax_nonce: cfg.nonce || '',
      });
      var resp = await fetch(cfg.ajaxUrl, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
        body: body.toString(),
      });
      if (resp.status === 401 || resp.status === 403) {
        var expired = new Error(i18n.sessionExpired || 'Session expired — please reload the page.');
        expired.sessionExpired = true;
        throw expired;
      }
      if (!resp.ok) throw new Error('HTTP ' + resp.status);
      var json = await resp.json();
      if (!json || !json.success || !json.data || !json.data.status) {
        var invalid = new Error(i18n.sessionExpired || 'Session expired — please reload the page.');
        invalid.sessionExpired = true;
        throw invalid;
      }
      failures = 0;
      errorNotice = null;
      activeWork = render(json.data.status || {});
    } catch (err) {
      failures += 1;
      if (!errorNotice) errorNotice = el('div', 'wdg-webp-poll-error', null, box);
      errorNotice.replaceChildren();
      el('p', '', (i18n.connectionLost || 'Connection interrupted.') + ' ' + (err.message || ''), errorNotice);
      if (err.sessionExpired || failures >= 3) {
        var retry = el('button', 'button', err.sessionExpired ? (i18n.reloadPage || 'Reload page') : (i18n.retryConnection || 'Retry connection'), errorNotice);
        retry.type = 'button';
        retry.addEventListener('click', function () {
          if (err.sessionExpired) { window.location.reload(); return; }
          retry.disabled = true;
          failures = 0;
          poll();
        });
        return;
      }
      setTimeout(poll, 5000 * Math.pow(2, failures - 1));
      return;
    }
    if (activeWork) {
      setTimeout(poll, 2500);
    }
  }

  if (activeWork) {
    setTimeout(poll, 1500);
  }
})();
