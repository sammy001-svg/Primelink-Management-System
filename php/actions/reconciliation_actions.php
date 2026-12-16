<?php
/**
 * Reconciliation actions — Primelink Management System
 *
 * bank_save        save a bank reconciliation (statement date and balance,
 *                  the lines ticked as on the statement); with do=complete
 *                  sign it off, do=add_entry add a bank entry first (charges,
 *                  interest, transfers…), do=delete_entry remove one
 * bank_reopen      undo the latest completed bank reconciliation (admin)
 * creditor_save    save or complete a creditor statement reconciliation
 * creditor_reopen  reopen a completed creditor reconciliation (admin)
 * rec_delete       delete a draft reconciliation
 * debtors_signoff  record the receivables control reconciliation as at a date
 * assign_outflows  tie remittances or expenses recorded without an account
 *                  to the account they were paid from
 */

require_once __DIR__ . '/../includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/../includes/permissions.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/reconciliation.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../reconciliations.php');
    exit();
}

// Table changes commit open transactions: settle the schema first
ensureGlSchema($pdo);
ensureReconciliationSchema($pdo);

$action  = (string)($_POST['action'] ?? '');
$userId  = $_SESSION['user_id'] ?? null;
$isAdmin = ($_SESSION['role'] ?? '') === 'admin';

/** Back to a page of this application, with a message. */
function recBack(string $page, array $q = []): void {
    $q = array_filter($q, fn($v) => $v !== null && $v !== '');
    header('Location: ../' . $page . ($q ? (str_contains($page, '?') ? '&' : '?') . http_build_query($q) : ''));
    exit();
}

function recRollback(PDO $pdo): void {
    if ($pdo->inTransaction()) $pdo->rollBack();
}

/* ═══════════════════════════════════════════════════════════════════════
   BANK
   ═══════════════════════════════════════════════════════════════════════ */

if ($action === 'bank_save') {
    $accountId = (string)($_POST['account_id'] ?? '');
    $account   = getBankAccount($pdo, $accountId);
    if (!$account) recBack('reconciliations.php', ['error' => 'That account no longer exists.']);
    $page = 'bank_reconciliation.php?account=' . urlencode($accountId);

    if (!canDo($pdo, 'reconciliations', 'create')) recBack($page, ['error' => 'You do not have permission to prepare reconciliations.']);

    $do        = (string)($_POST['do'] ?? 'save');
    $asAt      = recDate($_POST['as_at'] ?? '') ?? date('Y-m-d');
    $statement = recAmount($_POST['statement_balance'] ?? '');
    $ref       = mb_substr(stmtOneLine((string)($_POST['statement_ref'] ?? '')), 0, 80);
    $notes     = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 4000);
    $ticks     = [];
    foreach ((array)($_POST['tick'] ?? []) as $k) $ticks[(string)$k] = true;

    $last = reconciliationLast($pdo, 'bank', $accountId);

    // ── A bank entry first, if one was asked for ──────────────────────
    if ($do === 'add_entry') {
        $dir      = ($_POST['entry_dir'] ?? '') === 'in' ? 'in' : 'out';
        $eDate    = recDate($_POST['entry_date'] ?? '') ?? $asAt;
        $eAmount  = recAmount($_POST['entry_amount'] ?? '');
        $category = (string)($_POST['entry_category'] ?? '');
        $desc     = mb_substr(stmtOneLine((string)($_POST['entry_description'] ?? '')), 0, 255);
        $eRef     = mb_substr(stmtOneLine((string)($_POST['entry_reference'] ?? '')), 0, 80);
        $counter  = (string)($_POST['entry_counter'] ?? '');

        if (!in_array($category, BANK_ENTRY_CATEGORIES[$dir], true)) $category = $dir === 'in' ? 'Other receipt' : 'Other payment';
        if ($desc === '') $desc = $category;
        $isTransfer = str_starts_with($category, 'Transfer');
        $counterAcc = $isTransfer && $counter !== '' && $counter !== $accountId ? getBankAccount($pdo, $counter) : null;

        if ($eAmount === null || $eAmount <= 0) {
            $error = 'Enter the amount of the bank entry.';
        } elseif ($last && $eDate <= $last['as_at']) {
            $error = 'That date falls in a period already reconciled (to ' . stmtDate($last['as_at']) . ').';
        } elseif ($isTransfer && !$counterAcc) {
            $error = 'Choose the other account for a transfer.';
        }
        if (!empty($error)) {
            // Keep what was ticked: save the draft, then report the problem
            $do = 'save';
        } else {
            try {
                $pdo->beginTransaction();
                $entryId    = generateUUID();
                $transferId = $counterAcc ? generateUUID() : null;
                $ins = $pdo->prepare("INSERT INTO bank_book_entries
                        (id, bank_account_id, entry_date, direction, amount, category, description, reference, counter_account_id, transfer_id, created_by)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $ins->execute([$entryId, $accountId, $eDate, $dir, $eAmount, $category, $desc, $eRef ?: null,
                               $counterAcc ? $counterAcc['id'] : null, $transferId, $userId]);
                if ($counterAcc) {
                    // The same transfer seen from the other account
                    $ins->execute([generateUUID(), $counterAcc['id'], $eDate, $dir === 'out' ? 'in' : 'out', $eAmount,
                                   $dir === 'out' ? 'Transfer in' : 'Transfer out', $desc, $eRef ?: null, $accountId, $transferId, $userId]);
                }
                $pdo->commit();
                $ticks['entry:' . $entryId] = true;   // entries come off the statement, so they are on it
                logAction($pdo, 'bank_entry_added', 'Reconciliations', $entryId,
                    "{$category} {$dir} " . number_format($eAmount, 2) . ' — ' . $account['name'] . ($counterAcc ? ' / ' . $counterAcc['name'] : ''));
                $do = 'save';
                $flash = 'Bank entry added and ticked.';
            } catch (Throwable $e) {
                recRollback($pdo);
                error_log('bank entry: ' . $e->getMessage());
                $error = 'The bank entry could not be saved.';
                $do = 'save';
            }
        }
    }

    // ── Or an entry removed ───────────────────────────────────────────
    if ($do === 'delete_entry') {
        $entryId = (string)($_POST['entry_id'] ?? '');
        try {
            $st = $pdo->prepare("SELECT * FROM bank_book_entries WHERE id = ? AND bank_account_id = ?");
            $st->execute([$entryId, $accountId]);
            $entry = $st->fetch();
            $group = [];
            if ($entry) {
                if (!empty($entry['transfer_id'])) {
                    $g = $pdo->prepare("SELECT id FROM bank_book_entries WHERE transfer_id = ?");
                    $g->execute([$entry['transfer_id']]);
                    $group = $g->fetchAll(PDO::FETCH_COLUMN);
                } else {
                    $group = [$entryId];
                }
            }
            $in = $group ? implode(',', array_fill(0, count($group), '?')) : "''";
            $c  = $pdo->prepare("SELECT COUNT(*) FROM bank_cleared WHERE source_type = 'entry' AND source_id IN ($in)");
            $c->execute($group);
            if (!$entry) {
                $error = 'That entry no longer exists.';
            } elseif ((int)$c->fetchColumn() > 0) {
                $error = 'That entry is on a completed reconciliation (here or, for a transfer, on the other account) and cannot be deleted.';
            } else {
                $pdo->beginTransaction();
                $pdo->prepare("DELETE FROM bank_book_entries WHERE id IN ($in)")->execute($group);
                $pdo->prepare("DELETE FROM reconciliation_items WHERE item_kind = 'tick' AND source_type = 'entry' AND source_id IN ($in)")->execute($group);
                $pdo->commit();
                unset($ticks['entry:' . $entryId]);
                logAction($pdo, 'bank_entry_deleted', 'Reconciliations', $entryId,
                    $entry['category'] . ' ' . number_format((float)$entry['amount'], 2) . ' — ' . $account['name']);
                $flash = 'Bank entry deleted.';
            }
        } catch (Throwable $e) {
            recRollback($pdo);
            error_log('bank entry delete: ' . $e->getMessage());
            $error = 'The entry could not be deleted.';
        }
        $do = 'save';
    }

    // ── The reconciliation itself ─────────────────────────────────────
    $lines = bankBookLines($pdo, $accountId);
    $valid = [];
    foreach ($lines as $l) {
        if (!$l['cleared_on'] && $l['date'] <= $asAt && isset($ticks[$l['key']])) $valid[$l['key']] = true;
    }
    $fig = bankRecFigures($account, $lines, $asAt, (float)($statement ?? 0), $valid);

    $complete = $do === 'complete';
    if ($complete) {
        if (!canDo($pdo, 'reconciliations', 'edit')) {
            $error = 'You can prepare reconciliations but not complete them. Save it for someone who can.';
        } elseif ($statement === null) {
            $error = 'Enter the closing balance shown on the bank statement.';
        } elseif ($asAt > date('Y-m-d')) {
            $error = 'The statement date cannot be in the future.';
        } elseif ($last && $asAt <= $last['as_at']) {
            $error = 'The statement date must be after the last reconciled statement (' . stmtDate($last['as_at']) . ').';
        } elseif (abs($fig['difference']) >= 0.005) {
            $error = 'There is an unexplained difference of ' . recMoney($fig['difference'])
                   . '. Tick what is on the statement, add missing bank entries, or check the statement balance.';
        }
        if (!empty($error)) $complete = false;
    }

    try {
        $rec = reconciliationDraft($pdo, 'bank', $accountId);
        $pdo->beginTransaction();
        $recId = $rec['id'] ?? generateUUID();

        $summary = json_encode([
            'cleared_count'   => count($fig['ticked']),
            'cleared_in'      => $fig['cleared_in'],
            'cleared_out'     => $fig['cleared_out'],
            'outstanding_in'  => $fig['outstanding_in'],
            'outstanding_out' => $fig['outstanding_out'],
            'opening'         => (float)$account['opening_balance'],
        ]);

        if (!$rec) {
            $pdo->prepare("INSERT INTO reconciliations
                    (id, rec_type, subject_type, subject_id, subject_name, as_at, statement_ref, statement_balance,
                     book_balance, adjusted_balance, difference, status, notes, summary_json, prepared_by)
                    VALUES (?, 'bank', 'bank_account', ?, ?, ?, ?, ?, ?, ?, ?, 'Draft', ?, ?, ?)")
                ->execute([$recId, $accountId, mb_substr((string)$account['name'], 0, 150), $asAt, $ref ?: null, $fig['statement'],
                           $fig['book'], $fig['adjusted'], $fig['difference'], $notes ?: null, $summary, $userId]);
        } else {
            $pdo->prepare("UPDATE reconciliations
                    SET as_at = ?, statement_ref = ?, statement_balance = ?, book_balance = ?, adjusted_balance = ?,
                        difference = ?, notes = ?, summary_json = ?, subject_name = ?
                    WHERE id = ?")
                ->execute([$asAt, $ref ?: null, $fig['statement'], $fig['book'], $fig['adjusted'], $fig['difference'],
                           $notes ?: null, $summary, mb_substr((string)$account['name'], 0, 150), $recId]);
        }

        $pdo->prepare("DELETE FROM reconciliation_items WHERE reconciliation_id = ? AND item_kind IN ('tick', 'out_in', 'out_out')")->execute([$recId]);
        $item = $pdo->prepare("INSERT INTO reconciliation_items
                (reconciliation_id, item_kind, item_date, description, reference, amount, source_type, source_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)");

        if ($complete) {
            // What the statement showed is cleared for good
            $clr = $pdo->prepare("INSERT INTO bank_cleared (source_type, source_id, bank_account_id, cleared_on, reconciliation_id)
                                  VALUES (?, ?, ?, ?, ?)");
            foreach ($fig['ticked'] as $l) $clr->execute([$l['type'], $l['id'], $accountId, $asAt, $recId]);

            // What explains the difference is kept with it
            foreach ($fig['outstanding'] as $l) {
                $item->execute([$recId, $l['dir'] === 'in' ? 'out_in' : 'out_out', $l['date'],
                    mb_substr(trim($l['party'] . ($l['party'] !== '' && $l['description'] !== '' ? ' — ' : '') . $l['description']), 0, 255),
                    mb_substr(trim($l['doc'] . ($l['doc'] !== '' && $l['ref'] !== '' ? ' · ' : '') . $l['ref']), 0, 80) ?: null,
                    $l['amount'], $l['type'], $l['id']]);
            }
            $pdo->prepare("UPDATE reconciliations SET status = 'Completed', completed_by = ?, completed_at = NOW() WHERE id = ?")
                ->execute([$userId, $recId]);
        } else {
            foreach ($fig['ticked'] as $l) {
                $item->execute([$recId, 'tick', $l['date'], '', null, $l['amount'], $l['type'], $l['id']]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        recRollback($pdo);
        error_log('bank reconciliation save: ' . $e->getMessage());
        recBack($page, ['error' => 'The reconciliation could not be saved.']);
    }

    if ($complete) {
        logAction($pdo, 'bank_reconciliation_completed', 'Reconciliations', $recId,
            $account['name'] . ' as at ' . $asAt . ' — statement ' . number_format($fig['statement'], 2)
            . ', cash book ' . number_format($fig['book'], 2) . ', ' . count($fig['ticked']) . ' lines cleared');
        recBack('bank_reconciliation.php?id=' . urlencode($recId), ['success' => 'Reconciliation completed. The cash book agrees with the bank statement.']);
    }
    recBack($page, ['error' => $error ?? null, 'success' => empty($error) ? ($flash ?? 'Draft saved.') : null]);
}

if ($action === 'bank_reopen') {
    $recId = (string)($_POST['rec_id'] ?? '');
    $rec   = reconciliationById($pdo, $recId);
    $back  = $rec ? 'bank_reconciliation.php?id=' . urlencode($recId) : 'reconciliations.php';
    if (!$isAdmin) recBack($back, ['error' => 'Only an administrator can reopen a completed reconciliation.']);
    if (!$rec || $rec['rec_type'] !== 'bank' || $rec['status'] !== 'Completed') recBack($back, ['error' => 'Only a completed bank reconciliation can be reopened.']);

    $latest = reconciliationLast($pdo, 'bank', (string)$rec['subject_id']);
    if (!$latest || $latest['id'] !== $rec['id']) recBack($back, ['error' => 'Only the most recent reconciliation of an account can be reopened. Reopen the later ones first.']);
    if (reconciliationDraft($pdo, 'bank', (string)$rec['subject_id'])) recBack($back, ['error' => 'This account already has a draft reconciliation. Delete it first.']);

    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare("SELECT * FROM bank_cleared WHERE reconciliation_id = ?");
        $st->execute([$recId]);
        $item = $pdo->prepare("INSERT INTO reconciliation_items (reconciliation_id, item_kind, item_date, description, amount, source_type, source_id)
                               VALUES (?, 'tick', ?, '', 0, ?, ?)");
        foreach ($st->fetchAll() as $c) $item->execute([$recId, $c['cleared_on'], $c['source_type'], $c['source_id']]);
        $pdo->prepare("DELETE FROM bank_cleared WHERE reconciliation_id = ?")->execute([$recId]);
        $pdo->prepare("DELETE FROM reconciliation_items WHERE reconciliation_id = ? AND item_kind IN ('out_in', 'out_out')")->execute([$recId]);
        $pdo->prepare("UPDATE reconciliations SET status = 'Draft', completed_by = NULL, completed_at = NULL WHERE id = ?")->execute([$recId]);
        $pdo->commit();
    } catch (Throwable $e) {
        recRollback($pdo);
        error_log('bank reopen: ' . $e->getMessage());
        recBack($back, ['error' => 'The reconciliation could not be reopened.']);
    }
    logAction($pdo, 'bank_reconciliation_reopened', 'Reconciliations', $recId, $rec['subject_name'] . ' as at ' . $rec['as_at']);
    recBack('bank_reconciliation.php?account=' . urlencode((string)$rec['subject_id']), ['success' => 'Reconciliation reopened as a draft. Its lines are ticked as they were.']);
}

/* ═══════════════════════════════════════════════════════════════════════
   CREDITORS
   ═══════════════════════════════════════════════════════════════════════ */

if ($action === 'creditor_save') {
    $type = ($_POST['subject_type'] ?? '') === 'supplier' ? 'supplier' : 'landlord';
    $sid  = mb_substr(trim((string)($_POST['subject_id'] ?? '')), 0, 150);
    $page = 'creditor_reconciliation.php?' . http_build_query(['type' => $type, 'subject' => $sid]);
    if (!canDo($pdo, 'reconciliations', 'create')) recBack($page, ['error' => 'You do not have permission to prepare reconciliations.']);

    $asAt   = recDate($_POST['as_at'] ?? '') ?? date('Y-m-d');
    if ($asAt > date('Y-m-d')) $asAt = date('Y-m-d');
    $theirs = recAmount($_POST['statement_balance'] ?? '');
    $ref    = mb_substr(stmtOneLine((string)($_POST['statement_ref'] ?? '')), 0, 80);
    $notes  = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 4000);
    $do     = (string)($_POST['do'] ?? 'save');

    $ours = creditorAccount($pdo, $type, $sid, $asAt);
    if (!$ours['ok']) recBack('reconciliations.php?tab=creditors', ['error' => 'That creditor could not be found.']);

    // Reconciling items: each moves their balance towards ours
    $items = [];
    $kinds = (array)($_POST['item_kind'] ?? []);
    foreach ($kinds as $i => $kind) {
        $kind   = array_key_exists((string)$kind, CREDITOR_ITEM_KINDS) ? (string)$kind : 'other';
        $amount = recAmount($_POST['item_amount'][$i] ?? '');
        $desc   = mb_substr(stmtOneLine((string)($_POST['item_desc'][$i] ?? '')), 0, 255);
        if ($amount === null || abs($amount) < 0.005) continue;
        $sign   = CREDITOR_ITEM_KINDS[$kind][1];
        $items[] = [
            'kind'   => $kind,
            'date'   => recDate($_POST['item_date'][$i] ?? ''),
            'desc'   => $desc,
            'ref'    => mb_substr(stmtOneLine((string)($_POST['item_ref'][$i] ?? '')), 0, 80),
            'amount' => $sign === 0 ? $amount : $sign * abs($amount),
        ];
    }

    $adjusted = round((float)($theirs ?? 0) + array_sum(array_column($items, 'amount')), 2);
    $diff     = round($adjusted - $ours['balance'], 2);

    $complete = $do === 'complete';
    if ($complete) {
        if (!canDo($pdo, 'reconciliations', 'edit'))  $error = 'You can prepare reconciliations but not complete them.';
        elseif ($theirs === null)                     $error = "Enter the balance shown on the creditor's statement.";
        elseif (abs($diff) >= 0.005)                  $error = 'There is an unexplained difference of ' . recMoney($diff) . '. Add the items that explain it.';
        if (!empty($error)) $complete = false;
    }

    try {
        $postedId = (string)($_POST['rec_id'] ?? '');
        $rec      = $postedId !== '' ? reconciliationById($pdo, $postedId) : null;
        if (!$rec || $rec['status'] !== 'Draft' || $rec['rec_type'] !== 'creditor') $rec = reconciliationDraft($pdo, 'creditor', $sid);

        $pdo->beginTransaction();
        $recId = $rec['id'] ?? generateUUID();
        if (!$rec) {
            $pdo->prepare("INSERT INTO reconciliations
                    (id, rec_type, subject_type, subject_id, subject_name, as_at, statement_ref, statement_balance,
                     book_balance, adjusted_balance, difference, status, notes, prepared_by)
                    VALUES (?, 'creditor', ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Draft', ?, ?)")
                ->execute([$recId, $type, $sid, mb_substr($ours['name'], 0, 150), $asAt, $ref ?: null, (float)($theirs ?? 0),
                           $ours['balance'], $adjusted, $diff, $notes ?: null, $userId]);
        } else {
            $pdo->prepare("UPDATE reconciliations SET as_at = ?, statement_ref = ?, statement_balance = ?, book_balance = ?,
                               adjusted_balance = ?, difference = ?, notes = ?, subject_name = ? WHERE id = ?")
                ->execute([$asAt, $ref ?: null, (float)($theirs ?? 0), $ours['balance'], $adjusted, $diff, $notes ?: null,
                           mb_substr($ours['name'], 0, 150), $recId]);
        }
        $pdo->prepare("DELETE FROM reconciliation_items WHERE reconciliation_id = ?")->execute([$recId]);
        $ins = $pdo->prepare("INSERT INTO reconciliation_items (reconciliation_id, item_kind, item_date, description, reference, amount)
                              VALUES (?, ?, ?, ?, ?, ?)");
        foreach ($items as $it) $ins->execute([$recId, $it['kind'], $it['date'], $it['desc'], $it['ref'] ?: null, $it['amount']]);

        if ($complete) {
            $pdo->prepare("UPDATE reconciliations SET status = 'Completed', completed_by = ?, completed_at = NOW() WHERE id = ?")
                ->execute([$userId, $recId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        recRollback($pdo);
        error_log('creditor reconciliation: ' . $e->getMessage());
        recBack($page, ['error' => 'The reconciliation could not be saved.']);
    }

    if ($complete) {
        logAction($pdo, 'creditor_reconciliation_completed', 'Reconciliations', $recId,
            $ours['name'] . ' as at ' . $asAt . ' — their balance ' . number_format((float)$theirs, 2) . ', ours ' . number_format($ours['balance'], 2));
    }
    recBack('creditor_reconciliation.php?id=' . urlencode($recId), [
        'error'   => $error ?? null,
        'success' => empty($error) ? ($complete ? 'Statement reconciled and completed.' : 'Draft saved.') : null,
    ]);
}

if ($action === 'creditor_reopen') {
    $recId = (string)($_POST['rec_id'] ?? '');
    $rec   = reconciliationById($pdo, $recId);
    $back  = 'creditor_reconciliation.php?id=' . urlencode($recId);
    if (!$isAdmin) recBack($back, ['error' => 'Only an administrator can reopen a completed reconciliation.']);
    if (!$rec || $rec['rec_type'] !== 'creditor' || $rec['status'] !== 'Completed') recBack($back, ['error' => 'Only a completed reconciliation can be reopened.']);
    if (reconciliationDraft($pdo, 'creditor', (string)$rec['subject_id'])) recBack($back, ['error' => 'This creditor already has a draft. Delete it first.']);

    $pdo->prepare("UPDATE reconciliations SET status = 'Draft', completed_by = NULL, completed_at = NULL WHERE id = ?")->execute([$recId]);
    logAction($pdo, 'creditor_reconciliation_reopened', 'Reconciliations', $recId, $rec['subject_name'] . ' as at ' . $rec['as_at']);
    recBack($back, ['success' => 'Reopened as a draft.']);
}

/* ═══════════════════════════════════════════════════════════════════════
   DRAFTS
   ═══════════════════════════════════════════════════════════════════════ */

if ($action === 'rec_delete') {
    $recId = (string)($_POST['rec_id'] ?? '');
    $rec   = reconciliationById($pdo, $recId);
    if (!$rec || $rec['status'] !== 'Draft') recBack('reconciliations.php?tab=history', ['error' => 'Only a draft can be deleted.']);
    if (!canDo($pdo, 'reconciliations', 'create')) recBack('reconciliations.php?tab=history', ['error' => 'You do not have permission to do that.']);

    try {
        $pdo->beginTransaction();
        $pdo->prepare("DELETE FROM reconciliation_items WHERE reconciliation_id = ?")->execute([$recId]);
        $pdo->prepare("DELETE FROM reconciliations WHERE id = ? AND status = 'Draft'")->execute([$recId]);
        $pdo->commit();
    } catch (Throwable $e) {
        recRollback($pdo);
        recBack('reconciliations.php?tab=history', ['error' => 'The draft could not be deleted.']);
    }
    logAction($pdo, 'reconciliation_draft_deleted', 'Reconciliations', $recId, reconciliationTypeLabel($rec['rec_type']) . ' — ' . $rec['subject_name']);
    $tab = $rec['rec_type'] === 'creditor' ? 'creditors' : ($rec['rec_type'] === 'debtors' ? 'debtors' : 'bank');
    recBack('reconciliations.php?tab=' . $tab, ['success' => 'Draft deleted.']);
}

/* ═══════════════════════════════════════════════════════════════════════
   DEBTORS
   ═══════════════════════════════════════════════════════════════════════ */

if ($action === 'debtors_signoff') {
    $asAt  = recDate($_POST['as_at'] ?? '') ?? date('Y-m-d');
    if ($asAt > date('Y-m-d')) $asAt = date('Y-m-d');
    $notes = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 4000);
    $page  = 'reconciliations.php?tab=debtors&as_at=' . urlencode($asAt);
    if (!canDo($pdo, 'reconciliations', 'edit')) recBack($page, ['error' => 'You do not have permission to sign off reconciliations.']);

    glCatchUp($pdo, 500);
    $aged    = agedDebtors($pdo, $asAt);
    $control = debtorsControl($pdo, $asAt);
    if (!empty($control['error'])) recBack($page, ['error' => $control['error']]);

    $diff = $control['difference'];
    if (abs($diff) >= 0.005 && $notes === '') {
        recBack($page, ['error' => 'There is an unexplained difference of ' . recMoney($diff) . '. Add a note explaining it before signing off.']);
    }

    $recId = generateUUID();
    $pdo->prepare("INSERT INTO reconciliations
            (id, rec_type, subject_type, subject_id, subject_name, as_at, statement_balance, book_balance, adjusted_balance,
             difference, status, notes, summary_json, prepared_by, completed_by, completed_at)
            VALUES (?, 'debtors', 'control', 'receivables', ?, ?, ?, ?, ?, ?, 'Completed', ?, ?, ?, ?, NOW())")
        ->execute([$recId, mb_substr('Receivables control — ' . trim(($control['account']['code'] ?? '') . ' ' . ($control['account']['name'] ?? '')), 0, 150),
                   $asAt, $control['ledger'], $control['sub_ledger'], $control['expected'], $diff, $notes ?: null,
                   json_encode(['lines' => $control['lines'], 'totals' => $aged['totals'], 'debtors' => $aged['debtors'],
                                'in_credit' => $aged['in_credit'], 'pending' => $control['pending']]),
                   $userId, $userId]);
    logAction($pdo, 'debtors_reconciliation_signed_off', 'Reconciliations', $recId,
        'As at ' . $asAt . ' — tenant accounts ' . number_format($control['sub_ledger'], 2) . ', ledger ' . number_format($control['ledger'], 2)
        . ', difference ' . number_format($diff, 2));
    recBack($page, ['success' => 'Debtors reconciliation as at ' . stmtDate($asAt) . ' signed off.']);
}

/* ═══════════════════════════════════════════════════════════════════════
   PAYMENTS OUT WITH NO ACCOUNT
   ═══════════════════════════════════════════════════════════════════════ */

if ($action === 'assign_outflows') {
    $page = 'reconciliations.php?tab=bank';
    if (!canDo($pdo, 'reconciliations', 'create') && !canDo($pdo, 'bank_accounts', 'edit')) {
        recBack($page, ['error' => 'You do not have permission to do that.']);
    }
    $account = getBankAccount($pdo, (string)($_POST['bank_account_id'] ?? ''));
    $what    = (string)($_POST['what'] ?? 'both');
    $method  = trim((string)($_POST['method'] ?? ''));
    if (!$account) recBack($page, ['error' => 'Choose the account the money was paid from.']);

    $n = 0;
    try {
        if (in_array($what, ['payouts', 'both'], true)) {
            $sql    = "UPDATE landlord_payouts SET bank_account_id = ?
                       WHERE (bank_account_id IS NULL OR bank_account_id = '') AND (status IS NULL OR status = 'Completed')";
            $params = [$account['id']];
            if ($method !== '') { $sql .= " AND COALESCE(payment_method, '') = ?"; $params[] = $method; }
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $n += $st->rowCount();
        }
        if (in_array($what, ['expenses', 'both'], true)) {
            $st = $pdo->prepare("UPDATE expenses SET bank_account_id = ? WHERE bank_account_id IS NULL OR bank_account_id = ''");
            $st->execute([$account['id']]);
            $n += $st->rowCount();
        }
    } catch (PDOException $e) {
        error_log('assign outflows: ' . $e->getMessage());
        recBack($page, ['error' => 'The payments could not be updated.']);
    }
    logAction($pdo, 'outflows_assigned', 'Reconciliations', (string)$account['id'], $n . ' payment(s) out assigned to ' . $account['name']);
    recBack($page, ['success' => $n . ' payment' . ($n === 1 ? '' : 's') . ' out now paid from ' . $account['name'] . '.']);
}

header('Location: ../reconciliations.php');
exit();
