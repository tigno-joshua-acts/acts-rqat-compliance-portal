// V4 CSP-safe Client Behavior (Modals, 2-Step Review, Presence, Filters, API Forms)
const apiErr = (d, fb) => (d && d.error && typeof d.error === 'object' ? d.error.message : d?.error) || fb;
document.querySelectorAll('[data-width]').forEach((el) => {
  el.style.width = el.getAttribute('data-width') || '0%';
});

// Collapsible Part I / Part II sections in Evaluation Tool
document.addEventListener('click', (event) => {
  const partBtn = event.target.closest('[data-part-toggle]');
  if (partBtn) {
    const slug = partBtn.getAttribute('data-part-toggle') || '';
    const expanded = partBtn.getAttribute('aria-expanded') === 'true';
    partBtn.setAttribute('aria-expanded', expanded ? 'false' : 'true');
    partBtn.textContent = (expanded ? '▸ ' : '▾ ') + partBtn.textContent.replace(/^[▾▸]\s*/, '');
    document.querySelectorAll(`tr[data-part="${slug}"]`).forEach((tr) => {
      if (tr.classList.contains('nested-req-row')) {
        if (expanded) tr.hidden = true;
      } else {
        tr.hidden = expanded;
      }
    });
    return;
  }

  const critExpBtn = event.target.closest('[data-crit-expand]');
  if (critExpBtn) {
    const targetId = critExpBtn.getAttribute('data-crit-expand') || '';
    const row = document.getElementById(targetId);
    if (row) {
      const expanded = critExpBtn.getAttribute('aria-expanded') === 'true';
      critExpBtn.setAttribute('aria-expanded', expanded ? 'false' : 'true');
      critExpBtn.textContent = (expanded ? '▸ ' : '▾ ') + critExpBtn.textContent.replace(/^[▾▸]\s*/, '');
      row.hidden = expanded;
    }
    return;
  }

  const grpPartBtn = event.target.closest('[data-toggle-part]');
  if (grpPartBtn) {
    const slug = grpPartBtn.getAttribute('data-toggle-part') || '';
    const expanded = grpPartBtn.getAttribute('aria-expanded') === 'true';
    grpPartBtn.setAttribute('aria-expanded', expanded ? 'false' : 'true');
    grpPartBtn.textContent = (expanded ? '▸ ' : '▾ ') + grpPartBtn.textContent.replace(/^[▾▸]\s*/, '');
    document.querySelectorAll(`tr[data-group-part="${slug}"]:not(.group-part-row), tr[data-part-grp="${slug}"]`).forEach((tr) => {
      tr.hidden = expanded;
    });
    return;
  }

  const grpAreaBtn = event.target.closest('[data-toggle-area]');
  if (grpAreaBtn) {
    const slug = grpAreaBtn.getAttribute('data-toggle-area') || '';
    const expanded = grpAreaBtn.getAttribute('aria-expanded') === 'true';
    grpAreaBtn.setAttribute('aria-expanded', expanded ? 'false' : 'true');
    grpAreaBtn.textContent = (expanded ? '▸ ' : '▾ ') + grpAreaBtn.textContent.replace(/^[▾▸]\s*/, '');
    document.querySelectorAll(`tr[data-area-grp="${slug}"]`).forEach((tr) => {
      tr.hidden = expanded;
    });
    return;
  }

  const cwFilter = event.target.closest('[data-cw-filter]');
  if (cwFilter) {
    const kind = cwFilter.getAttribute('data-cw-filter') || 'ALL';
    document.querySelectorAll('[data-cw-filter]').forEach((b) => b.classList.remove('is-active'));
    cwFilter.classList.add('is-active');
    document.querySelectorAll('tr[data-cw-type]').forEach((tr) => {
      tr.hidden = kind !== 'ALL' && tr.getAttribute('data-cw-type') !== kind;
    });
    document.querySelectorAll('tr[data-cw-child-of]').forEach((child) => {
      const parentId = child.getAttribute('data-cw-child-of') || '';
      const parent = document.getElementById(`d-${parentId}`);
      if (parent && parent.hidden) {
        child.hidden = true;
      } else {
        const btn = document.querySelector(`[data-crit-expand="deliv-ctx-${parentId}"]`);
        child.hidden = !(btn && btn.getAttribute('aria-expanded') === 'true');
      }
    });
  }
});

// Live Roster table filtering
function applyRosterFilters() {
  const st = (document.getElementById('rf-status')?.value || '').toLowerCase();
  const q = (document.getElementById('rf-search')?.value || '').trim().toLowerCase();
  let visible = 0;
  let total = 0;
  document.querySelectorAll('tr[data-roster-row]').forEach((tr) => {
    total++;
    const rowSt = tr.getAttribute('data-status') || '';
    const txt = (tr.textContent || '').toLowerCase();
    const matchSt = !st || rowSt === st;
    const matchQ = !q || txt.includes(q);
    const show = matchSt && matchQ;
    tr.hidden = !show;
    if (show) visible++;
  });
  const emptyRow = document.getElementById('rf-empty-row');
  if (emptyRow) emptyRow.hidden = visible > 0 || total === 0;
  const liveCount = document.getElementById('rf-live-count');
  if (liveCount && total > 0) {
    liveCount.textContent = (st || q) ? `Showing ${visible} of ${total} officers` : '';
  }
}
document.getElementById('rf-status')?.addEventListener('change', applyRosterFilters);
document.getElementById('rf-search')?.addEventListener('input', applyRosterFilters);

// Collapse All / Expand All on Per-Person Tracker
document.getElementById('trk-collapse-all')?.addEventListener('click', (e) => {
  const btn = e.currentTarget;
  const collapse = btn.getAttribute('data-collapsed') !== '1';
  btn.setAttribute('data-collapsed', collapse ? '1' : '0');
  btn.textContent = collapse ? 'Expand All' : 'Collapse All';
  document.querySelectorAll('[data-toggle-area]').forEach((ab) => {
    ab.setAttribute('aria-expanded', collapse ? 'false' : 'true');
    ab.textContent = (collapse ? '▸ ' : '▾ ') + ab.textContent.replace(/^[▾▸]\s*/, '');
  });
  document.querySelectorAll('#tracker-sheet tr[data-area-grp]').forEach((tr) => {
    tr.hidden = collapse;
  });
});

function resetWizardModal(modal) {
  if (!modal) return;
  const s1 = modal.querySelector('[data-wiz-step="1"]');
  const s2 = modal.querySelector('[data-wiz-step="2"]');
  const err = modal.querySelector('[data-wiz-err]');
  const sum = modal.querySelector('[data-wiz-summary]');
  if (s1) s1.hidden = false;
  if (s2) s2.hidden = true;
  if (err) { err.hidden = true; err.textContent = ''; }
  if (sum) sum.innerHTML = '';
  const upd1 = modal.querySelector('#upd-step-1');
  const upd2 = modal.querySelector('#upd-step-2');
  const updErr = modal.querySelector('#upd-err');
  const updSum = modal.querySelector('#upd-summary');
  if (upd1) upd1.hidden = false;
  if (upd2) upd2.hidden = true;
  if (updErr) { updErr.hidden = true; updErr.textContent = ''; }
  if (updSum) updSum.innerHTML = '';
}

function resetModalForms(modal) {
  if (!modal) return;
  modal.querySelectorAll('form').forEach((f) => f.reset());
  modal.querySelectorAll('details[open]').forEach((d) => d.removeAttribute('open'));
  modal.querySelectorAll('[data-toggle-pw]').forEach((btn) => {
    const inp = document.getElementById(btn.getAttribute('data-toggle-pw') || '');
    if (inp) inp.type = 'password';
    btn.textContent = 'Show';
    btn.setAttribute('aria-pressed', 'false');
    btn.setAttribute('aria-label', 'Show password');
  });
  resetWizardModal(modal);
}

let lastModalOpener = null;

function getOpenModal() {
  return document.querySelector('.wizard-modal-backdrop:not([hidden]), .modal-backdrop:not([hidden])');
}

function getModalFocusable(modal) {
  return Array.from(modal.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'))
    .filter((el) => el.offsetParent !== null && !el.closest('[hidden]'));
}

function openModal(modal, opener = null, focusTarget = null) {
  if (!modal) return;
  lastModalOpener = opener || (document.activeElement instanceof HTMLElement ? document.activeElement : null);
  modal.hidden = false;
  requestAnimationFrame(() => {
    const target = focusTarget || getModalFocusable(modal)[0];
    if (target && typeof target.focus === 'function') target.focus();
  });
}

function closeAllModals() {
  document.querySelectorAll('.modal-backdrop, .wizard-modal-backdrop').forEach((m) => {
    m.hidden = true;
    resetModalForms(m);
  });
  if (lastModalOpener && document.contains(lastModalOpener) && typeof lastModalOpener.focus === 'function') {
    lastModalOpener.focus();
  }
  lastModalOpener = null;
}

document.getElementById('nav-toggle')?.addEventListener('click', () => {
  const sb = document.getElementById('primary-sidebar');
  const btn = document.getElementById('nav-toggle');
  if (!sb || !btn) return;
  const open = sb.classList.toggle('is-open');
  btn.setAttribute('aria-expanded', open ? 'true' : 'false');
});

document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape') {
    if (getOpenModal()) closeAllModals();
    return;
  }
  if (e.key === 'Tab') {
    const modal = getOpenModal();
    if (!modal) return;
    const items = getModalFocusable(modal);
    if (items.length === 0) return;
    const first = items[0];
    const last = items[items.length - 1];
    if (e.shiftKey && document.activeElement === first) {
      e.preventDefault();
      last.focus();
    } else if (!e.shiftKey && document.activeElement === last) {
      e.preventDefault();
      first.focus();
    }
  }
});

document.addEventListener('click', (event) => {
  if (event.target.closest('[data-print-page]')) {
    document.dispatchEvent(new CustomEvent('rqat:sync-print-layout'));
    window.print();
    return;
  }

  const copyBtn = event.target.closest('[data-copy-target]');
  if (copyBtn) {
    const el = document.getElementById(copyBtn.getAttribute('data-copy-target') || '');
    const text = (el?.textContent || '').trim();
    if (text && navigator.clipboard?.writeText) {
      navigator.clipboard.writeText(text).then(() => {
        const prev = copyBtn.textContent;
        copyBtn.textContent = 'Copied';
        setTimeout(() => { copyBtn.textContent = prev; }, 1500);
      }).catch(() => {});
    }
    return;
  }

  if (event.target.closest('[data-close-modal]') || event.target.classList.contains('modal-backdrop') || event.target.classList.contains('wizard-modal-backdrop')) {
    closeAllModals();
    return;
  }

  const pwBtn = event.target.closest('[data-toggle-pw]');
  if (pwBtn) {
    const inp = document.getElementById(pwBtn.getAttribute('data-toggle-pw') || '');
    if (inp) {
      const show = inp.type === 'password';
      inp.type = show ? 'text' : 'password';
      pwBtn.textContent = show ? 'Hide' : 'Show';
      pwBtn.setAttribute('aria-pressed', show ? 'true' : 'false');
      pwBtn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    }
    return;
  }

  const openModalBtn = event.target.closest('[data-open-modal]');
  if (openModalBtn) {
    const target = document.getElementById(openModalBtn.getAttribute('data-open-modal') || '');
    if (target) {
      resetModalForms(target);
      openModal(target, openModalBtn);
    }
    return;
  }

  const wizNext = event.target.closest('[data-wiz-next]');
  if (wizNext) {
    const form = wizNext.closest('form[data-wizard="1"]');
    const s1 = form?.querySelector('[data-wiz-step="1"]');
    const s2 = form?.querySelector('[data-wiz-step="2"]');
    const sum = form?.querySelector('[data-wiz-summary]');
    if (!form || !s1 || !s2 || !sum) return;
    if (!form.reportValidity()) return;
    sum.innerHTML = '';
    s1.querySelectorAll('label.modal-label').forEach((lbl) => {
      const ctrl = lbl.querySelector('input, select, textarea');
      if (!ctrl || ctrl.type === 'hidden') return;
      const key = (lbl.childNodes[0]?.textContent || '').trim() || ctrl.name || 'Field';
      let val = '';
      if (ctrl.tagName === 'SELECT') {
        val = Array.from(ctrl.selectedOptions).map((o) => o.textContent.trim()).join(', ') || '(none)';
      } else {
        val = (ctrl.value || '').trim() || '(blank)';
      }
      const row = document.createElement('div');
      row.className = 'wizard-diff-row';
      const kEl = document.createElement('span');
      kEl.className = 'wizard-diff-key';
      kEl.textContent = key;
      const vEl = document.createElement('span');
      vEl.className = 'wizard-diff-val';
      vEl.textContent = val;
      row.appendChild(kEl);
      row.appendChild(vEl);
      sum.appendChild(row);
    });
    s1.hidden = true;
    s2.hidden = false;
    return;
  }

  const wizBack = event.target.closest('[data-wiz-back]');
  if (wizBack) {
    const form = wizBack.closest('form[data-wizard="1"]');
    const s1 = form?.querySelector('[data-wiz-step="1"]');
    const s2 = form?.querySelector('[data-wiz-step="2"]');
    if (s1 && s2) { s2.hidden = true; s1.hidden = false; }
    return;
  }

  const trBtn = event.target.closest('[data-transition-row]');
  if (trBtn) {
    const row = JSON.parse(trBtn.getAttribute('data-transition-row') || '{}');
    const target = trBtn.getAttribute('data-target-status') || row.v4_status || 'Drafting';
    const mode = trBtn.getAttribute('data-mode') || 'transition';
    const modal = document.getElementById('modal-update-task');
    if (!modal) return;
    const orig = row.v4_status || 'Not Started';
    const isExec = (row.task_type || 'DOCUMENT') === 'EXECUTION';
    modal.dataset.origStatus = orig;
    document.getElementById('upd-id').value = row.deliverable_id || '';
    document.getElementById('upd-ver').value = row.row_version || 1;
    document.getElementById('upd-type').value = row.task_type || 'DOCUMENT';
    document.getElementById('upd-target-status').value = target;
    document.getElementById('upd-mode').value = mode;
    document.getElementById('upd-title').textContent = row.title || '';
    document.getElementById('upd-from-badge').textContent = orig;
    document.getElementById('upd-to-badge').textContent = mode === 'links' ? `${target} (Edit Links)` : target;
    document.getElementById('upd-rev-url').value = row.for_review_url || '';
    document.getElementById('upd-fin-url').value = row.finalized_url || '';
    const noteEl = document.getElementById('upd-note');
    if (noteEl) noteEl.value = row.completion_note || '';
    const reasonEl = document.getElementById('upd-reason');
    if (reasonEl) reasonEl.value = '';

    const guide = document.getElementById('upd-guide-text');
    if (guide) {
      if (mode === 'links') {
        guide.innerHTML = '<strong>What you need to do:</strong> Update the Google Drive Working Folder or Final PDF URL while keeping this item in <em>For Review</em>.';
      } else if (target === 'Drafting' && orig === 'Not Started') {
        guide.innerHTML = '<strong>What you need to do:</strong> Move this requirement into active <em>Drafting</em> (0.25 pts). You can attach your Working Folder URL now or when submitting for review.';
      } else if (target === 'For Review' && orig === 'Drafting') {
        guide.innerHTML = isExec
          ? '<strong>What you need to do:</strong> Enter a brief completion note or optional proof link, then submit this task for Steering Committee review (0.50 pts).'
          : '<strong>What you need to do:</strong> Attach the Google Drive <strong>Working Folder (For Review) URL</strong> so Steering Committee reviewers can inspect your draft (0.50 pts).';
      } else if (target === 'Finalized') {
        guide.innerHTML = isExec
          ? '<strong>What you need to do:</strong> Confirm the execution task is complete to mark it <em>Finalized</em> (1.00 pt).'
          : '<strong>What you need to do:</strong> Verify and attach the locked <strong>Final PDF URL</strong> before approving this requirement as <em>Finalized</em> (1.00 pt).';
      } else if (target === 'Drafting' && orig === 'For Review') {
        guide.innerHTML = '<strong>What you need to do:</strong> Return this item to <em>Drafting</em> and state what needs revision so the Lead PIC knows what to fix.';
      } else if (target === 'For Review' && orig === 'Finalized') {
        guide.innerHTML = '<strong>What you need to do:</strong> Reopen this finalized item back to <em>For Review</em> and note why further review is needed.';
      } else {
        guide.innerHTML = '<strong>What you need to do:</strong> Confirm the status reset below.';
      }
    }

    document.getElementById('upd-doc-fields').hidden = isExec;
    document.getElementById('upd-exec-fields').hidden = !isExec;
    const revWrap = document.getElementById('upd-rev-wrap');
    const finWrap = document.getElementById('upd-fin-wrap');
    if (revWrap) revWrap.hidden = isExec || (target === 'Finalized' && mode !== 'links');
    if (finWrap) finWrap.hidden = isExec || (target !== 'Finalized' && mode !== 'links');
    const reasonWrap = document.getElementById('upd-reason-wrap');
    if (reasonWrap) reasonWrap.hidden = !((orig === 'For Review' && target === 'Drafting') || (orig === 'Finalized' && target === 'For Review'));

    document.getElementById('upd-step-1').hidden = false;
    document.getElementById('upd-step-2').hidden = true;
    document.getElementById('upd-err').hidden = true;
    openModal(modal, trBtn);
    return;
  }

  const reaBtn = event.target.closest('[data-reassign-row]');
  if (reaBtn) {
    const row = JSON.parse(reaBtn.getAttribute('data-reassign-row') || '{}');
    document.getElementById('rea-id').value = row.deliverable_id || '';
    document.getElementById('rea-ver').value = row.row_version || 1;
    const reaBanner = document.getElementById('rea-item-banner');
    if (reaBanner) {
      reaBanner.textContent = (row.doc_code ? row.doc_code + ' — ' : '') + (row.title || 'Deliverable');
    }
    const reaLead = document.getElementById('rea-lead');
    if (reaLead && row.lead_officer_id) {
      reaLead.value = String(row.lead_officer_id);
    }
    const reaCo = document.getElementById('rea-co');
    if (reaCo) {
      reaCo.value = row.co_owner_officer_id ? String(row.co_owner_officer_id) : '';
    }
    const reaReason = document.getElementById('rea-reason');
    if (reaReason) reaReason.value = '';
    openModal(document.getElementById('modal-reassign-task'), reaBtn);
    return;
  }

  const invBtn = event.target.closest('[data-roster-invite]');
  if (invBtn) {
    const off = JSON.parse(invBtn.getAttribute('data-roster-invite') || '{}');
    const modal = document.getElementById('modal-roster-invite');
    if (modal) {
      resetWizardModal(modal);
      document.getElementById('inv-oid').value = off.officer_id || '';
      const loginInp = document.getElementById('inv-login');
      if (loginInp) {
        loginInp.value = off.login_id || '';
      }
      const banner = document.getElementById('inv-officer-banner');
      if (banner) {
        banner.textContent = `${off.full_name || 'Officer'} (${off.institute || 'Institutional'} • ${off.roles || 'PIC'} • ${off.status || 'Pending'})`;
      }
      openModal(modal, invBtn, loginInp);
    }
    return;
  }

  const editProfBtn = event.target.closest('[data-roster-edit]');
  if (editProfBtn) {
    const off = JSON.parse(editProfBtn.getAttribute('data-roster-edit') || '{}');
    const modal = document.getElementById('modal-roster-edit');
    if (modal) {
      resetModalForms(modal);
      document.getElementById('ed-oid').value = off.officer_id || '';
      document.getElementById('ed-hon').value = off.honorific || '';
      document.getElementById('ed-first').value = off.first_name || '';
      document.getElementById('ed-mid').value = off.middle_name || '';
      document.getElementById('ed-last').value = off.last_name || '';
      document.getElementById('ed-cred').value = off.credentials || '';
      document.getElementById('ed-title').value = off.institutional_title || '';
      document.getElementById('ed-desig').value = off.committee_designation || '';
      openModal(modal, editProfBtn, document.getElementById('ed-first'));
    }
    return;
  }

  const strBtn = event.target.closest('[data-edit-structure]');
  if (strBtn) {
    const row = JSON.parse(strBtn.getAttribute('data-edit-structure') || '{}');
    document.getElementById('str-id').value = row.deliverable_id || '';
    document.getElementById('str-ver').value = row.row_version || 1;
    document.getElementById('str-prog').value = row.program_scope || 'BSCS';
    document.getElementById('str-type').value = row.task_type || 'DOCUMENT';
    document.getElementById('str-code').value = row.doc_code || '';
    document.getElementById('str-date').value = row.target_gate_date || '2027-01-09';
    document.getElementById('str-pic').value = String(row.lead_officer_id || '');
    const strCo = document.getElementById('str-co');
    if (strCo) {
      strCo.value = row.co_owner_officer_id ? String(row.co_owner_officer_id) : '';
    }
    document.getElementById('str-area').value = row.eval_area || '';
    document.getElementById('str-art').value = row.title || '';
    const strDesc = document.getElementById('str-desc');
    if (strDesc) {
      strDesc.value = row.requirement_description || '';
    }
    document.getElementById('str-find').value = row.finding_summary || '';
    const mapped = Array.isArray(row.mapped_section_ids) && row.mapped_section_ids.length > 0
      ? row.mapped_section_ids.map(String)
      : (row.section_id ? [String(row.section_id)] : []);
    const primarySel = document.getElementById('str-primary-sec');
    if (primarySel) {
      primarySel.value = (row.section_id && Number(row.section_id) > 0) ? String(row.section_id) : (mapped[0] || '');
    }
    const secSel = document.getElementById('str-secs');
    if (secSel) {
      Array.from(secSel.options).forEach((opt) => {
        opt.selected = mapped.includes(opt.value);
      });
    }
    const strModal = document.getElementById('modal-edit-structure');
    if (strModal) {
      resetWizardModal(strModal);
      openModal(strModal, strBtn);
    }
    return;
  }

  const arcBtn = event.target.closest('[data-archive-row]');
  if (arcBtn) {
    const row = JSON.parse(arcBtn.getAttribute('data-archive-row') || '{}');
    document.getElementById('arc-id').value = row.deliverable_id || '';
    document.getElementById('arc-ver').value = row.row_version || 1;
    document.getElementById('arc-title').textContent = row.title || '';
    const arcModal = document.getElementById('modal-archive-deliverable');
    if (arcModal) {
      resetWizardModal(arcModal);
      openModal(arcModal, arcBtn);
    }
    return;
  }

  const rstBtn = event.target.closest('[data-restore-row]');
  if (rstBtn) {
    const row = JSON.parse(rstBtn.getAttribute('data-restore-row') || '{}');
    const csrf = document.getElementById('active-viewers-bar')?.getAttribute('data-presence-csrf') || '';
    fetch('/api/tracker/restore', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ _csrf: csrf, deliverable_id: row.deliverable_id, row_version: row.row_version }),
    }).then((r) => r.json()).then((d) => {
      if (!d.ok) alert(apiErr(d, 'Restore failed.'));
      else window.location.reload();
    });
    return;
  }

  const secBtn = event.target.closest('[data-edit-section]');
  if (secBtn) {
    const sec = JSON.parse(secBtn.getAttribute('data-edit-section') || '{}');
    document.getElementById('sec-id').value = sec.section_id || '';
    document.getElementById('sec-code-lbl').textContent = sec.section_code || '';
    document.getElementById('sec-part').value = sec.part_type || 'PART_I';
    document.getElementById('sec-title').value = sec.title || '';
    openModal(document.getElementById('modal-edit-section'), secBtn);
    return;
  }

  const resBtn = event.target.closest('[data-resolve-reassign]');
  if (resBtn) {
    const csrf = document.getElementById('active-viewers-bar')?.getAttribute('data-presence-csrf') || '';
    fetch('/api/tracker/resolve-reassignment', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        _csrf: csrf,
        deliverable_id: Number(resBtn.getAttribute('data-resolve-reassign')),
        decision: resBtn.getAttribute('data-decision') || 'decline',
      }),
    }).then((r) => r.json()).then((d) => {
      if (d.ok) window.location.reload();
      else alert(apiErr(d, 'Unable to process reassignment.'));
    }).catch(() => {});
    return;
  }

  const binderBtn = event.target.closest('[data-binder-check]');
  if (binderBtn) {
    const csrf = document.getElementById('active-viewers-bar')?.getAttribute('data-presence-csrf') || '';
    const did = Number(binderBtn.getAttribute('data-deliverable-id') || 0);
    const prog = binderBtn.getAttribute('data-program') || '';
    const nextState = binderBtn.getAttribute('data-in-binder') !== '1';
    binderBtn.disabled = true;
    fetch('/api/tracker/binder-check', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ _csrf: csrf, deliverable_id: did, program_code: prog, in_binder: nextState }),
    }).then((r) => r.json()).then((d) => {
      binderBtn.disabled = false;
      if (!d.ok) {
        alert(apiErr(d, 'Failed to update binder status.'));
        return;
      }
      const inB = Boolean(d.in_binder);
      binderBtn.setAttribute('data-in-binder', inB ? '1' : '0');
      binderBtn.setAttribute('aria-pressed', inB ? 'true' : 'false');
      binderBtn.classList.toggle('btn-acts-success', inB);
      binderBtn.classList.toggle('btn-acts-outline', !inB);
      binderBtn.classList.toggle('is-in-binder', inB);
      binderBtn.textContent = inB ? `✓ In ${prog} Binder` : `☐ Not in ${prog} Binder`;
    }).catch(() => { binderBtn.disabled = false; });
    return;
  }

  const resFnBtn = event.target.closest('[data-resolve-finding]');
  if (resFnBtn) {
    const fn = JSON.parse(resFnBtn.getAttribute('data-resolve-finding') || '{}');
    document.getElementById('res-fn-id').value = fn.comment_id || '';
    document.getElementById('res-fn-note').value = '';
    const prev = document.getElementById('res-fn-preview');
    if (prev) prev.textContent = `${fn.code || ''} (${fn.tag || ''}): ${fn.body || ''}`;
    openModal(document.getElementById('modal-resolve-finding'), resFnBtn);
    return;
  }

  const reopenFnBtn = event.target.closest('[data-reopen-finding]');
  if (reopenFnBtn) {
    const csrf = document.getElementById('active-viewers-bar')?.getAttribute('data-presence-csrf') || '';
    fetch('/api/tracker/comment/resolve', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        _csrf: csrf,
        comment_id: Number(reopenFnBtn.getAttribute('data-reopen-finding')),
        action: 'reopen',
      }),
    }).then((r) => r.json()).then((d) => {
      if (d.ok) window.location.reload();
      else alert(apiErr(d, 'Unable to reopen finding.'));
    }).catch(() => {});
    return;
  }

  const archFnBtn = event.target.closest('[data-archive-finding]');
  if (archFnBtn) {
    const [cid, action] = (archFnBtn.getAttribute('data-archive-finding') || '').split(':');
    const csrf = document.getElementById('active-viewers-bar')?.getAttribute('data-presence-csrf') || '';
    fetch('/api/tracker/comment/archive', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ _csrf: csrf, comment_id: Number(cid), action: action || 'archive' }),
    }).then((r) => r.json()).then((d) => {
      if (d.ok) window.location.reload();
      else alert(apiErr(d, 'Unable to update finding.'));
    }).catch(() => {});
    return;
  }

  const delFnBtn = event.target.closest('[data-delete-finding]');
  if (delFnBtn) {
    if (!window.confirm('Permanently delete this finding? This cannot be undone.')) return;
    const csrf = document.getElementById('active-viewers-bar')?.getAttribute('data-presence-csrf') || '';
    fetch('/api/tracker/comment/delete', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ _csrf: csrf, comment_id: Number(delFnBtn.getAttribute('data-delete-finding')) }),
    }).then((r) => r.json()).then((d) => {
      if (d.ok) window.location.reload();
      else alert(apiErr(d, 'Unable to delete finding.'));
    }).catch(() => {});
    return;
  }

  const expandBtn = event.target.closest('[data-toggle-expand]');
  if (expandBtn) {
    const bodyEl = expandBtn.previousElementSibling;
    if (bodyEl) {
      const clamped = bodyEl.classList.toggle('is-clamped');
      expandBtn.textContent = clamped ? 'Show full note' : 'Show less';
    }
    return;
  }

  const moreBtn = event.target.closest('[data-toggle-insights-more]');
  if (moreBtn) {
    const expanded = moreBtn.getAttribute('data-expanded') === '1';
    moreBtn.setAttribute('data-expanded', expanded ? '0' : '1');
    document.querySelectorAll('#dash-insights-feed [data-insight-extra="1"]').forEach((el) => {
      el.hidden = expanded;
    });
    const extraCnt = moreBtn.getAttribute('data-extra-count') || '';
    moreBtn.textContent = expanded ? `Show ${extraCnt} more updates` : 'Show fewer updates';
    return;
  }

  const dashTab = event.target.closest('[data-dash-mode-tab]');
  if (dashTab) {
    const mode = dashTab.getAttribute('data-dash-mode-tab') || 'execution';
    document.querySelectorAll('[data-dash-mode-tab]').forEach((t) => {
      const active = t === dashTab;
      t.classList.toggle('is-active', active);
      t.setAttribute('aria-selected', active ? 'true' : 'false');
    });
    document.querySelectorAll('[data-dash-mode-panel]').forEach((p) => {
      p.hidden = p.getAttribute('data-dash-mode-panel') !== mode;
    });
    return;
  }

  const pill = event.target.closest('.filter-pill');
  if (pill) {
    const grp = pill.closest('[data-filter-group]');
    if (!grp) return;
    const mode = grp.getAttribute('data-filter-group');
    const val = pill.getAttribute('data-filter-val') || 'all';
    grp.querySelectorAll('.filter-pill').forEach((p) => p.classList.toggle('is-active', p === pill));
    if (mode === 'findings') {
      document.querySelectorAll('#findings-feed [data-finding-state]').forEach((el) => {
        el.hidden = val !== 'all' && el.getAttribute('data-finding-state') !== val;
      });
    } else if (mode === 'comments') {
      document.querySelectorAll('#comments-feed [data-comment-kind]').forEach((el) => {
        el.hidden = val !== 'all' && el.getAttribute('data-comment-kind') !== val;
      });
    } else if (mode === 'deliv-findings') {
      const targetId = grp.getAttribute('data-filter-target') || '';
      document.querySelectorAll(`#${targetId} [data-finding-state]`).forEach((el) => {
        el.hidden = val !== 'all' && el.getAttribute('data-finding-state') !== val;
      });
    } else if (mode === 'deliv-comments') {
      const targetId = grp.getAttribute('data-filter-target') || '';
      document.querySelectorAll(`#${targetId} [data-comment-kind]`).forEach((el) => {
        el.hidden = val !== 'all' && el.getAttribute('data-comment-kind') !== val;
      });
    } else if (mode === 'dash-insights') {
      applyDashInsightsFilters();
    }
  }
});

function applyDashInsightsFilters() {
  const activePill = document.querySelector('[data-filter-group="dash-insights"] .filter-pill.is-active');
  const val = activePill ? (activePill.getAttribute('data-filter-val') || 'all') : 'all';
  const authorId = document.querySelector('[data-insight-author-filter]')?.value || '0';
  const moreToggle = document.querySelector('[data-toggle-insights-more]');
  const expanded = moreToggle?.getAttribute('data-expanded') === '1';
  document.querySelectorAll('#dash-insights-feed [data-insight-kind]').forEach((el) => {
    const kindOk = val === 'all' || el.getAttribute('data-insight-kind') === val;
    const authorOk = authorId === '0' || el.getAttribute('data-insight-author-id') === authorId;
    if (!kindOk || !authorOk) {
      el.hidden = true;
    } else if (val === 'all' && authorId === '0') {
      el.hidden = !expanded && el.getAttribute('data-insight-extra') === '1';
    } else {
      el.hidden = false;
    }
  });
  if (moreToggle) moreToggle.hidden = val !== 'all' || authorId !== '0';
}

document.querySelector('[data-insight-author-filter]')?.addEventListener('change', applyDashInsightsFilters);

document.querySelector('.dash-mode-tabs')?.addEventListener('keydown', (e) => {
  if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
  const tabs = Array.from(document.querySelectorAll('[data-dash-mode-tab]'));
  const idx = tabs.indexOf(document.activeElement);
  if (idx < 0 || tabs.length < 2) return;
  e.preventDefault();
  const next = tabs[(idx + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
  next.focus();
  next.click();
});

document.getElementById('str-primary-sec')?.addEventListener('change', (ev) => {
  const sel = ev.target;
  const val = sel.value;
  if (!val) return;
  const opt = sel.selectedOptions[0];
  const secSel = document.getElementById('str-secs');
  if (secSel) {
    const selectedVals = Array.from(secSel.selectedOptions).map((o) => o.value);
    if (selectedVals.length <= 1) {
      Array.from(secSel.options).forEach((o) => { o.selected = o.value === val; });
    } else {
      Array.from(secSel.options).forEach((o) => { if (o.value === val) o.selected = true; });
    }
  }
  const areaInp = document.getElementById('str-area');
  if (areaInp && opt) {
    const grpLbl = opt.parentElement?.getAttribute('label') || '';
    const partLbl = grpLbl.startsWith('Part I:') ? 'Part I' : 'Part II';
    const areaPart = opt.textContent.split(' — ')[0].trim();
    if (areaPart) areaInp.value = `${partLbl} — ${areaPart}`;
  }
});

document.getElementById('upd-review-btn')?.addEventListener('click', () => {
  const modal = document.getElementById('modal-update-task');
  const nextStatus = document.getElementById('upd-target-status').value;
  const mode = document.getElementById('upd-mode').value || 'transition';
  const origStatus = modal?.dataset.origStatus || '';
  const isExec = document.getElementById('upd-type').value === 'EXECUTION';
  const diff = document.getElementById('upd-diff');
  diff.innerHTML = '';
  const addDiff = (k, v) => {
    const r = document.createElement('div');
    r.className = 'wizard-diff-row';
    const ke = document.createElement('span'); ke.className = 'wizard-diff-key'; ke.textContent = k;
    const ve = document.createElement('span'); ve.className = 'wizard-diff-val'; ve.textContent = v;
    r.appendChild(ke); r.appendChild(ve); diff.appendChild(r);
  };
  addDiff('Transition', mode === 'links' ? `${origStatus} (Edit Links)` : `${origStatus} -> ${nextStatus}`);
  if (isExec) {
    addDiff('Completion Note', document.getElementById('upd-note')?.value || '(none)');
  } else {
    if (!document.getElementById('upd-rev-wrap')?.hidden) {
      addDiff('Working Folder URL', document.getElementById('upd-rev-url').value || '(blank)');
    }
    if (!document.getElementById('upd-fin-wrap')?.hidden) {
      addDiff('Final PDF URL', document.getElementById('upd-fin-url').value || '(blank)');
    }
  }
  if (!document.getElementById('upd-reason-wrap')?.hidden) {
    addDiff('Reason / Note', document.getElementById('upd-reason')?.value || '(none)');
  }
  document.getElementById('upd-step-1').hidden = true;
  document.getElementById('upd-step-2').hidden = false;
});

document.getElementById('upd-back-btn')?.addEventListener('click', () => {
  document.getElementById('upd-step-2').hidden = true;
  document.getElementById('upd-step-1').hidden = false;
});

document.getElementById('upd-commit-btn')?.addEventListener('click', async () => {
  const errEl = document.getElementById('upd-err');
  errEl.hidden = true;
  const mode = document.getElementById('upd-mode').value || 'transition';
  const targetStatus = document.getElementById('upd-target-status').value;
  const endpoint = mode === 'links' ? '/api/tracker/update' : '/api/tracker/transition';
  const payload = {
    _csrf: document.getElementById('upd-csrf').value,
    deliverable_id: Number(document.getElementById('upd-id').value),
    row_version: Number(document.getElementById('upd-ver').value),
    v4_status: targetStatus,
    target_status: targetStatus,
    for_review_url: document.getElementById('upd-rev-url').value,
    finalized_url: document.getElementById('upd-fin-url').value,
    completion_note: document.getElementById('upd-note')?.value || '',
    transition_note: document.getElementById('upd-reason')?.value || '',
  };
  const res = await fetch(endpoint, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  });
  const data = await res.json();
  if (!res.ok || !data.ok) {
    errEl.textContent = apiErr(data, 'Transition failed.');
    errEl.hidden = false;
    return;
  }
  window.location.reload();
});

document.getElementById('add-task-type')?.addEventListener('change', (e) => {
  const lbl = document.getElementById('add-code-label');
  if (!lbl) return;
  const isExec = e.target.value === 'EXECUTION';
  const input = lbl.querySelector('input');
  lbl.textContent = isExec ? 'Task Code (TSK-...) ' : 'Doc Code (DOC-...) ';
  if (input) lbl.appendChild(input);
});

document.addEventListener('submit', async (e) => {
  const form = e.target.closest('form[data-api-form]');
  if (!form) return;
  e.preventDefault();
  const submitBtn = form.querySelector('button[type="submit"]');
  const origText = submitBtn ? submitBtn.textContent : '';
  if (submitBtn) {
    submitBtn.disabled = true;
    submitBtn.setAttribute('aria-busy', 'true');
    submitBtn.textContent = 'Saving...';
  }
  const restoreBtn = () => {
    if (submitBtn) {
      submitBtn.disabled = false;
      submitBtn.removeAttribute('aria-busy');
      submitBtn.textContent = origText;
    }
  };
  const fd = new FormData(form);
  const body = Object.fromEntries(fd.entries());
  if (fd.has('section_ids[]')) {
    body.section_ids = fd.getAll('section_ids[]').map(Number).filter((n) => n > 0);
    delete body['section_ids[]'];
  }
  if (body.section_id && Number(body.section_id) > 0 && Array.isArray(body.section_ids)) {
    const pid = Number(body.section_id);
    if (!body.section_ids.includes(pid)) {
      body.section_ids.unshift(pid);
    }
  }
  try {
    const res = await fetch(form.getAttribute('data-api-form'), {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    });
    if (res.status === 401) {
      window.location.href = '/login';
      return;
    }
    const data = await res.json();
    if (!res.ok || !data.ok) {
      restoreBtn();
      let msg = apiErr(data, 'Action failed.');
      if (res.status === 409) {
        msg = apiErr(data, 'This record was updated by someone else.') + ' Reload the page to get the latest version.';
      } else if (res.status === 423) {
        msg = apiErr(data, 'This compliance cycle is read-only.') + ' Switch to an Active cycle to make changes.';
      } else if (res.status === 429) {
        const retry = res.headers.get('Retry-After') || '60';
        msg = apiErr(data, 'Too many requests.') + ` Please wait ${retry}s before retrying.`;
      }
      const errEl = form.querySelector('[data-wiz-err]');
      if (errEl) {
        errEl.textContent = msg;
        errEl.hidden = false;
      } else {
        alert(msg);
      }
      return;
    }
    window.location.reload();
  } catch {
    restoreBtn();
    alert('Network error. Please try again.');
  }
});

// Auto-apply GET filter forms when dropdowns change or search clears/debounces
(function initPrintPreviewControls() {
  const sheet = document.querySelector('.ched-print-sheet');
  if (!sheet) return;
  const paperSel = document.querySelector('[data-print-paper]');
  const orientSel = document.querySelector('[data-print-orientation]');
  const badge = document.querySelector('[data-print-layout-badge]');

  const applyPageLayout = () => {
    const paper = paperSel ? paperSel.value : (sheet.getAttribute('data-default-paper') || 'short');
    const orient = orientSel ? orientSel.value : (sheet.getAttribute('data-default-orientation') || 'landscape');
    sheet.classList.toggle('is-paper-short', paper === 'short');
    sheet.classList.toggle('is-paper-folio', paper === 'folio');
    sheet.classList.toggle('is-orient-portrait', orient === 'portrait');
    sheet.classList.toggle('is-orient-landscape', orient === 'landscape');

    const isFolio = paper === 'folio';
    const isPort = orient === 'portrait';
    if (badge) {
      badge.textContent = `${isFolio ? 'Folio (8.5" x 13")' : 'Short (8.5" x 11")'} \u2022 ${isPort ? 'Portrait' : 'Landscape'}`;
    }
  };

  const syncBinderCols = () => {
    sheet.querySelectorAll('.binder-table').forEach((tbl) => {
      const ths = Array.from(tbl.querySelectorAll('thead th[data-base-width]'));
      const primary = ths.find((th) => th.hasAttribute('data-binder-primary-col'));
      if (!primary) return;
      let otherSum = 0;
      ths.forEach((th) => {
        if (th === primary) return;
        const hiddenByToggle =
          (th.classList.contains('binder-inbinder-col') && sheet.classList.contains('is-in-binder-hidden')) ||
          (th.classList.contains('ched-status-tag') && sheet.classList.contains('is-status-tags-hidden')) ||
          (th.classList.contains('binder-qr-col') && sheet.classList.contains('is-qr-hidden'));
        if (!hiddenByToggle) {
          otherSum += parseFloat(th.getAttribute('data-base-width') || '0') || 0;
        }
      });
      primary.style.width = `${Math.max(40, Math.round((100 - otherSum) * 10) / 10)}%`;
    });
  };

  applyPageLayout();
  document.querySelectorAll('[data-print-toggle]').forEach((t) => {
    const key = t.getAttribute('data-print-toggle');
    if (key) sheet.classList.toggle(`is-${key}-hidden`, !t.checked);
  });
  syncBinderCols();
  document.addEventListener('rqat:sync-binder-cols', syncBinderCols);
  paperSel?.addEventListener('change', applyPageLayout);
  orientSel?.addEventListener('change', applyPageLayout);
  window.addEventListener('beforeprint', applyPageLayout);
  document.addEventListener('rqat:sync-print-layout', applyPageLayout);

  document.addEventListener('click', (e) => {
    document.querySelectorAll('.print-customize-menu[open]').forEach((menu) => {
      if (!menu.contains(e.target)) menu.removeAttribute('open');
    });
  });
})();

document.addEventListener('change', (e) => {
  const toggle = e.target.closest('[data-print-toggle], [data-toggle-cover], [data-toggle-desc]');
  if (toggle) {
    const sheet = document.querySelector('.ched-print-sheet');
    if (sheet) {
      const key = toggle.getAttribute('data-print-toggle')
        || (toggle.hasAttribute('data-toggle-cover') ? 'cover' : 'desc');
      sheet.classList.toggle(`is-${key}-hidden`, !toggle.checked);
      document.dispatchEvent(new CustomEvent('rqat:sync-binder-cols'));
    }
    return;
  }
  const sel = e.target.closest('form[data-auto-submit] select');
  if (sel && sel.form) {
    sel.form.submit();
  }
});
let filterSearchTimer = null;
document.addEventListener('input', (e) => {
  const inp = e.target.closest('form[data-auto-submit] input[type="search"]');
  if (!inp || !inp.form) return;
  clearTimeout(filterSearchTimer);
  filterSearchTimer = setTimeout(() => inp.form.submit(), inp.value.trim() === '' ? 50 : 380);
});

// 15s Active Viewers Presence Heartbeat (read-only, preserves 30m idle timeout)
(function initPresence() {
  const bar = document.getElementById('active-viewers-bar');
  if (!bar) return;
  const csrf = bar.getAttribute('data-presence-csrf') || '';
  async function ping() {
    if (document.hidden) return;
    try {
      const res = await fetch('/api/presence/ping', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ _csrf: csrf, current_path: window.location.pathname }),
      });
      const data = await res.json();
      if (!data.ok || !Array.isArray(data.viewers)) return;
      bar.innerHTML = '';
      if (data.viewers.length === 0) return;
      const lbl = document.createElement('span');
      lbl.className = 'viewers-label';
      lbl.textContent = 'Active Viewers:';
      bar.appendChild(lbl);
      data.viewers.forEach((v, idx) => {
        const pill = document.createElement('span');
        pill.className = 'viewer-pill';
        pill.title = v.full_name || '';
        const av = document.createElement('span');
        av.className = 'viewer-avatar av-' + ((idx % 4) + 1);
        av.setAttribute('aria-hidden', 'true');
        av.textContent = v.initials || '?';
        pill.appendChild(av);
        bar.appendChild(pill);
      });
    } catch (_) {}
  }
  ping();
  setInterval(ping, 15000);
})();

// V5 Compliance Cycle Switcher & Lifecycle Management
(function initComplianceCycles() {
  async function selectCycle(cycleId, csrf, statusEl) {
    try {
      const res = await fetch('/api/cycles/select', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ cycle_id: Number(cycleId), _csrf: csrf }),
      });
      const data = await res.json();
      if (!res.ok || !data.ok) {
        alert(apiErr(data, 'Unable to switch compliance cycle.'));
        return;
      }
      if (statusEl && data.cycle) {
        statusEl.textContent = 'Switched to ' + (data.cycle.cycle_title || 'selected cycle');
      }
      const url = new URL(window.location.href);
      url.searchParams.delete('cycle_id');
      window.location.href = url.toString();
    } catch (_) {
      alert('Network error while switching compliance cycle.');
    }
  }

  const cycleSel = document.querySelector('[data-cycle-select]');
  if (cycleSel) {
    cycleSel.addEventListener('change', () => {
      const csrf = cycleSel.getAttribute('data-csrf') || '';
      const statusEl = document.getElementById('cycle-switch-status');
      selectCycle(cycleSel.value, csrf, statusEl);
    });
  }

  document.addEventListener('click', async (event) => {
    const switchBtn = event.target.closest('[data-switch-active-cycle]');
    if (switchBtn) {
      const cid = switchBtn.getAttribute('data-switch-active-cycle') || '';
      const csrf = switchBtn.getAttribute('data-csrf') || '';
      await selectCycle(cid, csrf, document.getElementById('cycle-switch-status'));
      return;
    }

    const showCycleErr = (msg) => {
      const modal = document.getElementById('modal-v5-cycles');
      const modalOpen = modal && !modal.hidden;
      const box = modalOpen ? document.getElementById('cycle-modal-alert') : document.getElementById('cycles-page-alert');
      if (box) {
        box.textContent = msg;
        box.hidden = false;
        box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
      } else {
        alert(msg);
      }
    };

    const editCycleBtn = event.target.closest('[data-edit-cycle]');
    if (editCycleBtn) {
      const modal = document.getElementById('modal-edit-cycle');
      if (modal) {
        try {
          const info = JSON.parse(editCycleBtn.getAttribute('data-edit-cycle') || '{}');
          const setVal = (id, v) => { const el = document.getElementById(id); if (el) el.value = v || ''; };
          setVal('ec-id', info.cycle_id);
          setVal('ec-title', info.cycle_title);
          setVal('ec-ref', info.ched_ref_no);
          setVal('ec-gate', info.internal_gate_date);
          setVal('ec-hard', info.ched_hard_stop_date);
          const scopeCsv = (info.program_scope_csv || '').split(',').map((s) => s.trim().toUpperCase()).filter(Boolean);
          setVal('ec-scope', scopeCsv.join(','));
          modal.querySelectorAll('[data-scope-check="ec-scope"]').forEach((cb) => {
            cb.checked = scopeCsv.includes(cb.value.toUpperCase());
          });
          openModal(modal, editCycleBtn);
        } catch (_) {}
      }
      return;
    }

    const openBtn = event.target.closest('#btn-open-cycle-modal');
    if (openBtn) {
      const modal = document.getElementById('modal-v5-cycles');
      const box = document.getElementById('cycle-modal-alert');
      if (box) box.hidden = true;
      if (modal) openModal(modal, openBtn);
      return;
    }

    const defBtn = event.target.closest('[data-cycle-default]');
    if (defBtn) {
      const cid = Number(defBtn.getAttribute('data-cycle-default') || 0);
      const csrf = defBtn.getAttribute('data-csrf') || '';
      const res = await fetch('/api/cycles/default', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ cycle_id: cid, _csrf: csrf }),
      });
      const data = await res.json();
      if (!res.ok || !data.ok) {
        showCycleErr(apiErr(data, 'Unable to set default cycle.'));
        return;
      }
      window.location.reload();
      return;
    }

    const statBtn = event.target.closest('[data-cycle-status-btn]');
    if (statBtn) {
      const [cidStr, nextStatus] = (statBtn.getAttribute('data-cycle-status-btn') || '').split(':');
      const count = Number(statBtn.getAttribute('data-cycle-count') || 0);
      const isHost = statBtn.getAttribute('data-is-part1-host') === '1';
      const csrf = statBtn.getAttribute('data-csrf') || '';
      if (nextStatus === 'LOCKED' || nextStatus === 'ARCHIVED') {
        const hostHint = isHost ? ' Note: if active child cycles inherit Part I from this host, transfer Part I ownership first.' : '';
        const ok = window.confirm(
          `Confirm ${nextStatus}: This cycle has ${count} deliverable(s). All edits, status updates, and binder toggles will become read-only.${hostHint} Continue?`
        );
        if (!ok) return;
      }
      const res = await fetch('/api/cycles/status', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ cycle_id: Number(cidStr), cycle_status: nextStatus, _csrf: csrf }),
      });
      const data = await res.json();
      if (!res.ok || !data.ok) {
        showCycleErr(apiErr(data, 'Unable to update cycle status.'));
        return;
      }
      window.location.reload();
    }
  });

  // Sync Primary Program Code & Multi-Select Program Checkboxes -> Program Scope CSV
  const syncScopeFromChecks = (scopeId) => {
    const target = document.getElementById(scopeId);
    if (!target) return;
    const vals = Array.from(document.querySelectorAll(`[data-scope-check="${scopeId}"]:checked`)).map((cb) => cb.value);
    target.value = vals.join(',');
    target.dispatchEvent(new Event('input'));
  };

  document.querySelectorAll('[data-scope-check]').forEach((cb) => {
    cb.addEventListener('change', () => {
      const scopeId = cb.getAttribute('data-scope-check') || '';
      const group = document.querySelector(`[data-scope-group="${scopeId}"]`);
      if (group) group.dataset.customized = '1';
      const checked = document.querySelectorAll(`[data-scope-check="${scopeId}"]:checked`);
      if (checked.length === 0) {
        cb.checked = true;
      }
      syncScopeFromChecks(scopeId);
    });
  });

  document.querySelectorAll('[data-sync-scope]').forEach((sel) => {
    sel.addEventListener('change', () => {
      const scopeId = sel.getAttribute('data-sync-scope') || '';
      const group = document.querySelector(`[data-scope-group="${scopeId}"]`);
      const val = sel.value === 'INST_BATCH' ? 'BSCS' : sel.value;
      if (group && group.dataset.customized !== '1') {
        document.querySelectorAll(`[data-scope-check="${scopeId}"]`).forEach((cb) => {
          cb.checked = cb.value === val || (sel.value === 'INST_BATCH' && ['BSCS', 'BSEMC', 'BSIS'].includes(cb.value));
        });
      } else {
        const box = document.querySelector(`[data-scope-check="${scopeId}"][value="${val}"]`);
        if (box) box.checked = true;
      }
      syncScopeFromChecks(scopeId);
    });
  });

  document.querySelectorAll('[data-preview-target]').forEach((srcSel) => {
    const prevId = srcSel.getAttribute('data-preview-target') || '';
    const prefix = prevId.replace(/-preview$/, '');
    const prevBox = document.getElementById(prevId);
    const scopeEl = document.getElementById(prefix + '-scope');
    const inheritEl = document.getElementById(prefix + '-inherit');
    const refreshPreview = async () => {
      if (!prevBox) return;
      const srcId = Number(srcSel.value || 0);
      if (srcId <= 0) {
        prevBox.textContent = 'Select a source cycle to preview how many deliverables will be cloned (reset to Not Started with Prior Cycle Ref PDF).';
        return;
      }
      const qs = new URLSearchParams({
        source_cycle_id: String(srcId),
        program_scope_csv: scopeEl ? scopeEl.value : 'BSCS',
        inherit_part1: inheritEl && inheritEl.checked ? '1' : '0',
      });
      try {
        const res = await fetch('/api/cycles/preview?' + qs.toString());
        const data = await res.json();
        if (res.ok && data.ok && data.preview) {
          const p = data.preview;
          prevBox.textContent = `Preview: ${p.total_to_clone} deliverables will be carried forward (${p.part1_count} Part I, ${p.part2_count} Part II), reset to Not Started with Prior Cycle Ref PDF.`;
        }
      } catch {
        prevBox.textContent = 'Unable to load carry-forward preview.';
      }
    };
    srcSel.addEventListener('change', refreshPreview);
    if (scopeEl) scopeEl.addEventListener('input', refreshPreview);
    if (inheritEl) inheritEl.addEventListener('change', refreshPreview);
  });

  // V5 Popovers (Quick Cycle Switcher, User Menu, ? Help, and ... Row Overflow Menus)
  const closeAllPopovers = () => {
    document.querySelectorAll('.popover-menu').forEach((m) => { m.hidden = true; });
    document.querySelectorAll('[data-popover-btn][aria-expanded="true"]').forEach((b) => {
      b.setAttribute('aria-expanded', 'false');
    });
  };
  document.addEventListener('click', (event) => {
    const btn = event.target.closest('[data-popover-btn]');
    if (btn) {
      event.stopPropagation();
      const targetId = btn.getAttribute('data-popover-btn') || '';
      const menu = document.getElementById(targetId);
      if (!menu) return;
      const wasOpen = !menu.hidden;
      closeAllPopovers();
      if (!wasOpen) {
        menu.hidden = false;
        btn.setAttribute('aria-expanded', 'true');
      }
      return;
    }
    if (!event.target.closest('.popover-menu')) {
      closeAllPopovers();
    }
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') closeAllPopovers();
  });

  // V5 2-Step Cycle Create Tabs
  document.addEventListener('click', (event) => {
    const tabBtn = event.target.closest('[data-cycle-step-go]');
    if (!tabBtn) return;
    const form = tabBtn.closest('form');
    if (!form) return;
    const step = tabBtn.getAttribute('data-cycle-step-go') || '1';
    form.querySelectorAll('[data-cycle-step-panel]').forEach((p) => {
      p.hidden = p.getAttribute('data-cycle-step-panel') !== step;
    });
    form.querySelectorAll('[data-cycle-step-go]').forEach((t) => {
      if (t.classList.contains('cycle-step-tab')) {
        t.classList.toggle('is-active', t.getAttribute('data-cycle-step-go') === step);
      }
    });
  });
  document.addEventListener('change', (event) => {
    const navSel = event.target.closest('[data-nav-select]');
    if (navSel && navSel.value) {
      window.location.href = navSel.value;
    }
  });
})();
