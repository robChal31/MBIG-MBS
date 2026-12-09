<?php include 'header.php'; 

// ===================== FILTER =====================
$start_date = $_POST['start_date'] ?? date('Y-m-d', strtotime('-1 year'));
$end_date   = $_POST['end_date']   ?? date('Y-m-d');

// Validasi format tanggal
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date)) $start_date = date('Y-m-d', strtotime('-1 year'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date))   $end_date   = date('Y-m-d');

$id_user = $_SESSION['id_user'];
$role    = $_SESSION['role'];


// ===================== QUERY =====================
$sql = "SELECT 
            b.id_draft,
            b.date AS Tanggal,
            c.generalname AS EC,
            IFNULL(seg.segment, b.segment) AS Segment,
            prog.name AS Program,
            IFNULL(sc.name, b.school_name) AS Sekolah,
            IF(b.jenis_pk = 1, 'Baru', 'Amandemen') AS Jenis_PK,
            pk.no_pk AS NoPK,
            pk.start_at AS Mulai,
            pk.expired_at AS Expired,
            b.alokasi,
            b.year,
            IFNULL(SUM(ct.qty), 0) AS total_qty,
            IFNULL(SUM(ct.usulan_harga), 0) AS total_usulan_harga,
            IFNULL(SUM(ct.qty * ct.usulan_harga), 0) AS omset,
            
            -- Total Benefit Keseluruhan
            IFNULL(dbl.total_benefit, 0) AS total_benefit,
            
            -- Total Benefit Per Tahun
            IFNULL(dbl.total_benefit_tahun1, 0) AS total_benefit_tahun1,
            IFNULL(dbl.total_benefit_tahun2, 0) AS total_benefit_tahun2,
            IFNULL(dbl.total_benefit_tahun3, 0) AS total_benefit_tahun3

        FROM draft_benefit b
        LEFT JOIN draft_approval a ON a.id_draft = b.id_draft
        LEFT JOIN segments seg ON seg.id = b.segment
        LEFT JOIN schools sc ON sc.id = b.school_name
        LEFT JOIN user c ON c.id_user = b.id_ec
        LEFT JOIN user_segments us ON us.id_user = b.id_ec AND us.segment_id = b.segment -- Tambahan JOIN
        LEFT JOIN pk pk ON pk.benefit_id = b.id_draft
        LEFT JOIN programs prog ON prog.name = b.program OR prog.code = b.program
        LEFT JOIN calc_table ct ON ct.id_draft = b.id_draft

        -- SUBQUERY HITUNG BENEFIT PER TAHUN
        LEFT JOIN (
            SELECT 
                id_draft, 
                SUM(calcValue) AS total_benefit,
                SUM(IFNULL(qty, 0) * IFNULL(manualValue, 0)) AS total_benefit_tahun1,
                SUM(IFNULL(qty2, 0) * IFNULL(manualValue, 0)) AS total_benefit_tahun2,
                SUM(IFNULL(qty3, 0) * IFNULL(manualValue, 0)) AS total_benefit_tahun3
            FROM draft_benefit_list
            GROUP BY id_draft
        ) dbl ON dbl.id_draft = b.id_draft 

        WHERE ";

// LOGIKA FILTER ROLE EC
if ($role == 'ec') {
    $sql .= " (a.id_user_approver = '$id_user'
               OR us.leadid  = '$id_user'
               OR us.leadid2 = '$id_user'
               OR us.leadid3 = '$id_user'
               OR b.id_ec = '$id_user') 
              AND ";
}

$sql .= " b.status = 1
            AND b.verified = 1
            AND b.confirmed = 1
            AND b.deleted_at IS NULL
            AND pk.start_at >= '" . mysqli_real_escape_string($conn, $start_date) . "'
            AND pk.start_at <= '" . mysqli_real_escape_string($conn, $end_date) . "'
        GROUP BY b.id_draft
        ORDER BY prog.name DESC";

$result = mysqli_query($conn, $sql);
if (!$result) die('Query error: ' . mysqli_error($conn));

$rows = [];
$sum_alokasi = $sum_qty = $sum_usulan = $sum_omset = 0;
// Tambahan variabel untuk total benefit
$sum_benefit = $sum_b1 = $sum_b2 = $sum_b3 = 0;

while ($r = mysqli_fetch_assoc($result)) {
    $rows[] = $r;
    $sum_alokasi += (float)$r['alokasi'];
    $sum_qty     += (float)$r['total_qty'];
    $sum_usulan  += (float)$r['total_usulan_harga'];
    $sum_omset   += (float)$r['omset'];
    
    // Tambahan akumulasi benefit
    $sum_benefit += (float)$r['total_benefit'];
    $sum_b1      += (float)$r['total_benefit_tahun1'];
    $sum_b2      += (float)$r['total_benefit_tahun2'];
    $sum_b3      += (float)$r['total_benefit_tahun3'];
}
?>
<style>
    table.dataTable tbody td { vertical-align: middle !important; }
    .rotate-icon { transition: transform .3s ease; }
    .collapse.show ~ .rotate-icon { transform: rotate(180deg); }

    .rpt-summary { border-radius: 12px; transition: transform .15s, box-shadow .15s; }
    .rpt-summary:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0,0,0,.08); }
    .rpt-summary .lbl { font-size: .7rem; font-weight: 600; color: #6b7280; text-transform: uppercase; letter-spacing: .05em; margin-bottom: .4rem; }
    .rpt-summary .val { font-size: 1.4rem; font-weight: 700; color: #111827; line-height: 1.2; }
    .rpt-summary .ico { width: 40px; height: 40px; border-radius: 10px; display: inline-flex; align-items: center; justify-content: center; font-size: 1.1rem; }

    .badge-pk { padding: .25rem .55rem; border-radius: 6px; font-size: .7rem; font-weight: 600; }
    .badge-pk.baru { background: #dbeafe; color: #1e40af; }
    .badge-pk.amandemen { background: #fef3c7; color: #92400e; }

    .rpt-table .txt-money { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .rpt-table .txt-center { text-align: center; }
</style>

<div class="content">
    <?php include 'navbar.php'; ?>
    <div class="container-fluid p-4">
        <div class="row">
            <div class="col-12">

                <!-- ====== SUMMARY CARDS ====== -->
                <div class="row g-3 mb-4">
                    <div class="col-md-3 col-sm-6">
                        <div class="bg-white p-4 shadow-sm rpt-summary">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <div class="lbl">Total Draft</div>
                                    <div class="val"><?= number_format(count($rows)) ?></div>
                                </div>
                                <div class="ico bg-primary bg-opacity-10 text-primary"><i class="fas fa-file-alt"></i></div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3 col-sm-6">
                        <div class="bg-white p-4 shadow-sm rpt-summary">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <div class="lbl">Total Alokasi</div>
                                    <div class="val"><?= number_format($sum_alokasi, 0, ',', '.') ?></div>
                                </div>
                                <div class="ico bg-success bg-opacity-10 text-success"><i class="fas fa-coins"></i></div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3 col-sm-6">
                        <div class="bg-white p-4 shadow-sm rpt-summary">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <div class="lbl">Total Usulan Harga</div>
                                    <div class="val"><?= number_format($sum_usulan, 0, ',', '.') ?></div>
                                </div>
                                <div class="ico bg-warning bg-opacity-10 text-warning"><i class="fas fa-tags"></i></div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3 col-sm-6">
                        <div class="bg-white p-4 shadow-sm rpt-summary">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <div class="lbl">Total Omset</div>
                                    <div class="val"><?= number_format($sum_omset, 0, ',', '.') ?></div>
                                </div>
                                <div class="ico bg-info bg-opacity-10 text-info"><i class="fas fa-chart-line"></i></div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row p-2">
                    <div class="bg-whites rounded h-100 p-4 shadow">

                        <!-- HEADER -->
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <div>
                                <h5 class="fw-bold mb-0">Budget Benefit Report</h5>
                                <small class="text-muted">
                                    Rekap alokasi budget dan omset dari PK aktif per periode
                                </small>
                            </div>
                        </div>

                        <!-- FILTER PERIODE -->
                        <div class="border rounded mb-4 shadow-sm p-3 bg-light-subtle">
                            <form method="POST" action="" id="filterForm">
                                <div class="row g-3 align-items-end">
                                    <div class="col-md-5 col-12">
                                        <label class="form-label fw-semibold">From</label>
                                        <input type="date"
                                            class="form-control"
                                            name="start_date"
                                            value="<?= htmlspecialchars($start_date) ?>">
                                    </div>

                                    <div class="col-md-5 col-12">
                                        <label class="form-label fw-semibold">Cut Off</label>
                                        <input type="date"
                                            class="form-control"
                                            name="end_date"
                                            value="<?= htmlspecialchars($end_date) ?>">
                                    </div>

                                    <div class="col-md-2 col-12 d-flex gap-2">
                                        <button type="submit" class="btn btn-primary btn-sm px-4 fw-semibold flex-fill">
                                            <i class="fas fa-filter me-1"></i> Apply
                                        </button>
                                        <a href="?" class="btn btn-outline-secondary btn-sm" title="Reset">
                                            <i class="fas fa-times"></i>
                                        </a>
                                    </div>
                                </div>
                            </form>
                        </div>

                        <!-- TABLE -->
                        <div class="table-responsive">
                            <table class="table align-middle rpt-table" id="table_id">
                                <thead class="table-light">
                                    <tr>
                                        <th class="txt-center" style="width:50px">ID Draft</th>
                                        <th>EC</th>
                                        <th>Sekolah</th>
                                        <th>Segment</th>
                                        <th>Program</th>
                                        <th class="txt-center">Jenis PK</th>
                                        <th>No PK</th>
                                        <th class="txt-center">Mulai</th>
                                        <th class="txt-center">Expired</th>
                                        <th class="txt-money">Qty</th>
                                        <th class="txt-money">Usulan Harga</th>
                                        <th class="txt-money">Omset</th>
                                        <th class="txt-money">Alokasi</th>
                                        <th class="txt-money">Cashback(%)</th>
                                        
                                        <!-- KOLOM BARU -->
                                        <th class="txt-money">Total Benefit</th>
                                        <th class="txt-money">Benefit Th 1</th>
                                        <th class="txt-money">Benefit Th 2</th>
                                        <th class="txt-money">Benefit Th 3</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($rows)): ?>
                                        <tr>
                                            <!-- Colspan diubah dari 14 ke 18 karena nambah 4 kolom -->
                                            <td colspan="18" class="text-center text-muted py-5">
                                                <i class="fas fa-inbox fa-2x d-block mb-2 opacity-50"></i>
                                                <div class="fw-semibold mb-1">Tidak ada data</div>
                                                <small>Coba ubah periode tanggal</small>
                                            </td>
                                        </tr>
                                    <?php else: $no = 1; foreach ($rows as $r): ?>
                                        <tr>
                                            <td class="txt-center text-muted"><?= $r['id_draft'] ?></td>
                                            <td class="fw-semibold"><?= htmlspecialchars($r['EC'] ?? '-') ?></td>
                                            <td><?= htmlspecialchars($r['Sekolah'] ?? '-') ?></td>
                                            <td><?= htmlspecialchars(ucfirst($r['Segment'] ?? '-')) ?></td>
                                            <td><?= htmlspecialchars($r['Program'] ?? '-') ?></td>
                                            <td class="txt-center">
                                                <span class="badge-pk <?= $r['Jenis_PK'] === 'Baru' ? 'baru' : 'amandemen' ?>">
                                                    <?= $r['Jenis_PK'] ?>
                                                </span>
                                            </td>
                                            <td class="font-monospace" style="font-size:.75rem"><?= htmlspecialchars($r['NoPK'] ?? '-') ?></td>
                                            <td class="txt-center"><?= $r['Mulai'] ? date('d M Y', strtotime($r['Mulai'])) : '-' ?></td>
                                            <td class="txt-center"><?= $r['Expired'] ? date('d M Y', strtotime($r['Expired'])) : '-' ?></td>
                                            <td class="txt-money"><?= number_format((float)$r['total_qty'], 0, ',', '.') ?></td>
                                            <td class="txt-money"><?= number_format((float)$r['total_usulan_harga'], 0, ',', '.') ?></td>
                                            <td class="txt-money fw-semibold text-success"><?= number_format((float)$r['omset'], 0, ',', '.') ?></td>
                                            <td class="txt-money"><?= number_format((float)$r['alokasi'], 0, ',', '.') ?></td>
                                            
                                            <!-- ISI KOLOM BARU -->
                                            <td class="txt-money text-secondary"><?= number_format((float)$r['cashback'], 0, ',', '.') ?></td>
                                            <td class="txt-money fw-bold text-primary"><?= number_format((float)$r['total_benefit'], 0, ',', '.') ?></td>
                                            <td class="txt-money text-secondary"><?= number_format((float)$r['total_benefit_tahun1'], 0, ',', '.') ?></td>
                                            <td class="txt-money text-secondary"><?= number_format((float)$r['total_benefit_tahun2'], 0, ',', '.') ?></td>
                                            <td class="txt-money text-secondary"><?= number_format((float)$r['total_benefit_tahun3'], 0, ',', '.') ?></td>
                                        </tr>
                                    <?php endforeach; endif; ?>
                                </tbody>
                                <!-- FOOTER TABLE (Jika mau diaktifkan, hapus tanda komentar) -->
                                <!-- <?php if (!empty($rows)): ?>
                                    <tfoot class="table-light">
                                        <tr class="fw-bold">
                                            <td colspan="7" class="text-end">TOTAL</td>
                                            <td class="txt-money"><?= number_format($sum_alokasi, 0, ',', '.') ?></td>
                                            <td colspan="3"></td>
                                            <td class="txt-money"><?= number_format($sum_qty, 0, ',', '.') ?></td>
                                            <td class="txt-money"><?= number_format($sum_usulan, 0, ',', '.') ?></td>
                                            <td class="txt-money text-success"><?= number_format($sum_omset, 0, ',', '.') ?></td>
                                            
                                            TAMBAHAN TOTAL KOLOM BARU
                                            <td class="txt-money text-primary"><?= number_format($sum_benefit, 0, ',', '.') ?></td>
                                            <td class="txt-money"><?= number_format($sum_b1, 0, ',', '.') ?></td>
                                            <td class="txt-money"><?= number_format($sum_b2, 0, ',', '.') ?></td>
                                            <td class="txt-money"><?= number_format($sum_b3, 0, ',', '.') ?></td>
                                        </tr>
                                    </tfoot>
                                <?php endif; ?> -->
                            </table>
                        </div>

                    </div>
                </div>
            </div>
        </div>
    </div>

<?php include 'footer.php'; ?>