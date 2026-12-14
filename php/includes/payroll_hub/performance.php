<?php
/**
 * Payroll hub — Performance management. Each review scores the employee on
 * weighted KPIs from 1 to 5; the weighted result is a score out of 100 and
 * a rating from Unsatisfactory to Outstanding.
 */

$reviews = staffAppraisals($pdo);
$scored  = array_filter($reviews, fn($r) => $r['score'] !== null);
$thisYr  = array_filter($reviews, fn($r) => substr((string)($r['period_end'] ?: $r['created_at']), 0, 4) === (string)$curYear);
$avg     = $scored ? round(array_sum(array_column($scored, 'score')) / count($scored), 1) : null;

// Latest scored review per employee, for the leaderboard and the distribution
$latestBy = [];
foreach ($scored as $r) if (!isset($latestBy[$r['employee_id']])) $latestBy[$r['employee_id']] = $r;
$board = array_values($latestBy);
usort($board, fn($a, $b) => (float)$b['score'] <=> (float)$a['score']);

$dist = array_fill_keys(array_keys(APPRAISAL_RATINGS), 0);
foreach ($latestBy as $r) if ($r['rating']) $dist[(int)$r['rating']]++;
$distMax = max(1, max($dist));
$distHex = [5 => '#16a34a', 4 => '#2563eb', 3 => '#64748b', 2 => '#d97706', 1 => '#dc2626'];

$reviewed  = array_flip(array_column($thisYr, 'employee_id'));
$notYet    = array_filter($employees, fn($emp) => !isset($reviewed[$emp['id']]));
$statusChip = ['Draft' => 'chip-slate', 'Submitted' => 'chip-orange', 'Acknowledged' => 'chip-green'];
?>

<div class="space-y-5">
    <div class="ph-tiles">
        <div class="ph-tile" style="--tone:#2563eb">
            <div class="ph-tile-l">Reviews in <?php echo $curYear; ?></div>
            <div class="ph-tile-v"><?php echo count($thisYr); ?></div>
            <div class="ph-tile-s"><?php echo count($notYet); ?> staff not yet reviewed</div>
        </div>
        <div class="ph-tile" style="--tone:#16a34a">
            <div class="ph-tile-l">Average score</div>
            <div class="ph-tile-v"><?php echo $avg !== null ? $avg . '%' : '—'; ?></div>
            <div class="ph-tile-s"><?php echo $avg !== null ? $e(APPRAISAL_RATINGS[appraisalRating($avg)]) : 'no scored reviews'; ?></div>
        </div>
        <div class="ph-tile" style="--tone:#7c3aed">
            <div class="ph-tile-l">Top performer</div>
            <div class="ph-tile-v" style="font-size:16px"><?php echo $board ? $e($board[0]['full_name']) : '—'; ?></div>
            <div class="ph-tile-s"><?php echo $board ? $e($board[0]['score'] . '% · ' . $board[0]['title']) : 'once reviews are scored'; ?></div>
        </div>
        <div class="ph-tile" style="--tone:#d97706">
            <div class="ph-tile-l">In progress</div>
            <div class="ph-tile-v"><?php echo count(array_filter($reviews, fn($r) => $r['status'] !== 'Acknowledged')); ?></div>
            <div class="ph-tile-s">draft or awaiting the employee</div>
        </div>
    </div>

    <div class="grid grid-cols-1 xl:grid-cols-3 gap-5">
        <div class="xl:col-span-2 ph-card overflow-hidden">
            <div class="ph-card-h">
                <div>
                    <div class="ph-card-t">Performance reviews</div>
                    <div class="ph-card-s">Score each KPI 1–5; weights decide how much each counts</div>
                </div>
                <?php if ($canCreate): ?><button class="btn-primary" onclick="openModal('appraisalModal')">Start review</button><?php endif; ?>
            </div>
            <?php if (!$reviews): ?>
            <div class="ph-empty">
                <b>No reviews yet</b>
                Start a review for an employee; it opens with KPIs suited to property management — collection rate, arrears,
                occupancy, maintenance turnaround — which you can change to fit the role.
            </div>
            <?php else: ?>
            <div class="overflow-x-auto">
                <table class="ph-table">
                    <thead><tr><th>Employee</th><th>Review</th><th>Reviewer</th><th>Score</th><th>Rating</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        <?php foreach ($reviews as $r):
                            $rating = $r['rating'] !== null ? (int)$r['rating'] : null;
                        ?>
                        <tr>
                            <td class="ph-who"><b><?php echo $e($r['full_name']); ?></b><span><?php echo $e(trim(($r['role_title'] ?? '') . ' · ' . ($r['department'] ?? ''), ' ·')); ?></span></td>
                            <td>
                                <b style="font-weight:600"><?php echo $e($r['title']); ?></b>
                                <div style="font-size:11px;color:var(--text-subtle)">
                                    <?php echo $r['period_start'] ? $e(date('M Y', strtotime($r['period_start']))) . ' – ' . $e(date('M Y', strtotime((string)$r['period_end']))) : (int)$r['kpi_count'] . ' KPIs'; ?>
                                </div>
                            </td>
                            <td><?php echo $e($r['reviewer'] ?: '—'); ?></td>
                            <td style="min-width:120px">
                                <?php if ($r['score'] !== null): ?>
                                <div class="flex items-center gap-2">
                                    <div class="ph-bar" style="flex:1"><i style="width:<?php echo (float)$r['score']; ?>%;background:<?php echo $distHex[$rating] ?? '#64748b'; ?>"></i></div>
                                    <b class="tabular" style="font-size:12px"><?php echo $e($r['score']); ?>%</b>
                                </div>
                                <?php else: ?><span style="color:var(--text-subtle);font-size:11.5px">Not scored</span><?php endif; ?>
                            </td>
                            <td><?php if ($rating): ?><span class="ph-chip chip-<?php echo ratingTone($rating); ?>"><?php echo $e(APPRAISAL_RATINGS[$rating]); ?></span><?php else: ?>—<?php endif; ?></td>
                            <td><span class="ph-chip <?php echo $statusChip[$r['status']] ?? 'chip-slate'; ?>"><?php echo $e($r['status']); ?></span></td>
                            <td class="num"><a class="ph-mini" href="appraisal.php?id=<?php echo $e($r['id']); ?>">Open →</a></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <div class="space-y-5">
            <div class="ph-card">
                <div class="ph-card-h"><div><div class="ph-card-t">How the team rates</div><div class="ph-card-s">Latest scored review per person</div></div></div>
                <div class="p-4 space-y-2.5">
                    <?php foreach (APPRAISAL_RATINGS as $k => $label): ?>
                    <div>
                        <div class="flex justify-between text-[12px]"><span style="color:var(--text)"><?php echo $e($label); ?></span><b><?php echo $dist[$k]; ?></b></div>
                        <div class="ph-bar" style="margin-top:3px"><i style="width:<?php echo round($dist[$k] / $distMax * 100); ?>%;background:<?php echo $distHex[$k]; ?>"></i></div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="ph-card">
                <div class="ph-card-h"><div><div class="ph-card-t">Not yet reviewed in <?php echo $curYear; ?></div></div></div>
                <div class="p-4 space-y-1.5">
                    <?php if (!$notYet): ?><p class="text-xs" style="color:var(--text-muted)">Everyone has a review this year.</p><?php endif; ?>
                    <?php foreach (array_slice($notYet, 0, 12) as $emp): ?>
                    <div class="flex items-center justify-between text-[12.5px]">
                        <span style="color:var(--text)"><?php echo $e($emp['full_name']); ?></span>
                        <?php if ($canCreate): ?><button class="ph-mini" onclick="openAppraisal('<?php echo $e($emp['id']); ?>')">Review</button><?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                    <?php if (count($notYet) > 12): ?><p class="text-[11px]" style="color:var(--text-subtle)">and <?php echo count($notYet) - 12; ?> more</p><?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>
