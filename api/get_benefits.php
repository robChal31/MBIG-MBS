<?php

include('../db_con.php');
$config = require('../config.php');
$helper = require('../helper.php');

header('Access-Control-Allow-Origin: ' . $config['mp_url']);
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-KEY');
header('Access-Control-Allow-Credentials: true');
header('Content-Type: application/json');

// Fungsi untuk response JSON
function jsonResponse($status, $message, $data = null, $httpCode = 200) {
    http_response_code($httpCode);
    echo json_encode([
        'status' => $status,
        'message' => $message,
        'data' => $data
    ]);
    exit();
}

// 🔥 Fungsi untuk menentukan quota aktif + rekap quota per tahun berdasarkan tanggal
function getActiveQuota($startAt, $expiredAt, $qty1, $qty2, $qty3, $usedQty1, $usedQty2, $usedQty3) {
    $startDate = new DateTime($startAt);
    $currentDate = new DateTime();
    $expiredDate = new DateTime($expiredAt);
    $currentDate->setTime(0, 0, 0);
    $expiredDate->setTime(0, 0, 0);
    $startDate->setTime(0, 0, 0);

    // 🔥 Data mentah quota tiap tahun (usage sudah dipisah per tahun di benefit_usages)
    $raw = [
        1 => ['qty' => (int)$qty1, 'used' => (int)$usedQty1],
        2 => ['qty' => (int)$qty2, 'used' => (int)$usedQty2],
        3 => ['qty' => (int)$qty3, 'used' => (int)$usedQty3],
    ];

    // 🔥 Hitung selisih bulan secara akurat untuk tahu sedang di tahun ke berapa
    $currentYear = null;

    if ($currentDate < $startDate) {
        // Belum mulai → anggap tahun ke-1
        $currentYear = 1;
    } else {
        $diff = $startDate->diff($currentDate);
        $totalMonths = ($diff->y * 12) + $diff->m;

        // 🔥 Jika selisih hari > 0 dan bulan sudah genap, tambah 1 bulan
        if ($diff->days >= 365 && $diff->m == 0 && $diff->d > 0) {
            $totalMonths = 12;
        }

        if ($totalMonths < 12) {
            $currentYear = 1;
        } elseif ($totalMonths < 24) {
            $currentYear = 2;
        } elseif ($totalMonths <= 36) {
            $currentYear = 3;
        }
    }

    // 🔥 Expired kalau lewat expired_at atau sudah lewat 3 tahun
    $isExpired = $currentDate > $expiredDate || $currentYear === null;
    $activeYear = $isExpired ? null : $currentYear;

    // 🔥 Rekap SEMUA tahun (termasuk tahun yang tidak aktif)
    $yearly = [];
    foreach ($raw as $year => $data) {
        $available = $data['qty'] - $data['used'];
        $yearly[] = [
            'year' => $year,
            'total' => $data['qty'],
            'used' => $data['used'],
            'available' => $available > 0 ? $available : 0,
            'is_active' => $year === $activeYear,
            'is_passed' => $currentYear !== null && $year < $currentYear,
            'is_future' => $currentYear !== null && $year > $currentYear,
        ];
    }

    // 🔥 Kalau expired, field utama tetap 0 (kompatibel dengan response lama)
    if ($isExpired) {
        return [
            'year' => null,
            'current_year' => $currentYear,
            'total' => 0,
            'used' => 0,
            'available' => 0,
            'is_expired' => true,
            'yearly' => $yearly,
        ];
    }

    $totalQuota = $raw[$currentYear]['qty'];
    $usedQuota = $raw[$currentYear]['used'];
    $availableQuota = $totalQuota - $usedQuota;

    return [
        'year' => $currentYear,
        'current_year' => $currentYear,
        'total' => $totalQuota,
        'used' => $usedQuota,
        'available' => $availableQuota > 0 ? $availableQuota : 0,
        'is_expired' => false,
        'yearly' => $yearly,
    ];
}

// Cek method
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse('error', 'Method not allowed', null, 405);
}

// Ambil input JSON
$input = json_decode(file_get_contents('php://input'), true);

if (!$input) {
    jsonResponse('error', 'Invalid JSON input', null, 400);
}

// Validasi token
$receivedToken = $input['token'] ?? $_SERVER['HTTP_X_API_KEY'] ?? null;
$expectedToken = $config['mbs_api_key'] ?? null;

if (!$expectedToken) {
    jsonResponse('error', 'API key not configured', null, 500);
}

if (!$receivedToken) {
    jsonResponse('error', 'API token is required', null, 401);
}

if ($receivedToken !== $expectedToken) {
    jsonResponse('error', 'Invalid API token', null, 401);
}

// Validasi email
$email = $input['email'] ?? null;

if (!$email) {
    jsonResponse('error', 'Email is required', null, 400);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    jsonResponse('error', 'Invalid email format', null, 400);
}

// Escape email untuk query
$email = mysqli_real_escape_string($conn, $email);

// 1. Cek user
$checkUserSql = "SELECT id, name, email, institution_id FROM mp_users WHERE email = '$email'";
$userResult = mysqli_query($conn, $checkUserSql);

if (mysqli_num_rows($userResult) == 0) {
    jsonResponse('error', 'User not found in mp_users', null, 200);
}

$user = mysqli_fetch_assoc($userResult);
$userId = $user['id'];

// 2. Ambil semua pk_id - TIDAK LANGSUNG RETURN 404
$getPksSql = "SELECT pk_id FROM mp_user_pks WHERE user_id = $userId";
$pksResult = mysqli_query($conn, $getPksSql);

$pkIds = [];
while ($row = mysqli_fetch_assoc($pksResult)) {
    $pkIds[] = $row['pk_id'];
}

// 3. Kalau ga ada PK, return sukses dengan data kosong
if (empty($pkIds)) {
    jsonResponse('success', 'No PK found for this user', [
        'user' => [
            'id' => $user['id'],
            'name' => $user['name'],
            'email' => $user['email'],
            'institution_id' => $user['institution_id']
        ],
        'benefits' => []
    ], 200);
}
$pkIdsString = implode(',', $pkIds);
$sql = "SELECT 
            p.id as pk_id, p.benefit_id, p.no_pk, p.start_at, p.expired_at, d.id_draft, d.id_benefit_list, d.id_template, d.benefit_name, d.subbenefit, d.description, d.keterangan, d.qty, d.qty2, d.qty3, d.manualValue, dt.subject,
            d.calcValue, d.pelaksanaan, d.type, d.status, d.isDeleted, d.note, d.updated_at, dt.redeemable, sb.group as subbenefit_group, dt.countable, prog.name as program, dt.satuan
        FROM mp_user_pks up
        INNER JOIN pk p ON up.pk_id = p.id
        INNER JOIN draft_benefit_list d ON p.benefit_id = d.id_draft
        LEFT JOIN draft_benefit as db on db.id_draft = d.id_draft
        LEFT JOIN programs as prog on (prog.name = db.program OR prog.code = db.program)
        LEFT JOIN draft_template_benefit as dt on dt.id_template_benefit = d.id_template
        LEFT JOIN benefits as b on dt.benefit = b.name
        LEFT JOIN subbenefits as sb on sb.benefit_id = b.id and sb.name = dt.subbenefit
        WHERE up.user_id = $userId AND dt.benefit NOT LIKE '%Dana Pengembangan%'
        ORDER BY p.expired_at DESC, dt.redeemable DESC, p.benefit_id, d.id_benefit_list
    ";

$result = mysqli_query($conn, $sql);

if (mysqli_num_rows($result) == 0) {
    jsonResponse('success', 'No benefits found for this user', [
        'user' => [
            'id' => $user['id'],
            'name' => $user['name'],
            'email' => $user['email'],
            'institution_id' => $user['institution_id']
        ],
        'benefits' => []
    ], 200);
    exit();
}

// 4. Susun response - GROUP BY benefit_id
$responseData = [
    'user' => [
        'id' => $user['id'],
        'name' => $user['name'],
        'email' => $user['email'],
        'institution_id' => $user['institution_id']
    ],
    'benefits' => []
];

$benefitsMap = [];

while ($row = mysqli_fetch_assoc($result)) {
    $benefitId = $row['benefit_id'];
    
    if (!isset($benefitsMap[$benefitId])) {
        $benefitsMap[$benefitId] = [
            'benefit_id' => $benefitId,
            'benefit_detail' => [],
            'related_pks' => []
        ];
    }
    
    // 🔥 Ambil usage data untuk benefit ini
    $usageSql = "SELECT 
                    COALESCE(SUM(qty1), 0) as total_qty1_used,
                    COALESCE(SUM(qty2), 0) as total_qty2_used,
                    COALESCE(SUM(qty3), 0) as total_qty3_used
                FROM benefit_usages 
                WHERE id_benefit_list = '{$row['id_benefit_list']}'";
    $usageResult = mysqli_query($conn, $usageSql);
    $usageData = mysqli_fetch_assoc($usageResult);
    
    $usedQty1 = $usageData['total_qty1_used'] ?? 0;
    $usedQty2 = $usageData['total_qty2_used'] ?? 0;
    $usedQty3 = $usageData['total_qty3_used'] ?? 0;
    
    // 🔥 Hitung active_quota PER BENEFIT (bukan per PK)
    $activeQuota = getActiveQuota(
        $row['start_at'],      // start_at dari PK
        $row['expired_at'],    // expired_at dari PK
        $row['qty'],           // qty dari benefit
        $row['qty2'],          // qty2 dari benefit
        $row['qty3'],          // qty3 dari benefit
        $usedQty1,
        $usedQty2,
        $usedQty3
    );
    
    // Add benefit detail dengan active_quota di DALAM benefit_item
    $benefitName = sanitizeText($row['benefit_name'], $helper['removeLocationOnText']);
    $benefitItem = [
        'id_benefit_list' => $row['id_benefit_list'],
        'id_draft' => $row['id_draft'],
        'id_template' => $row['id_template'],
        'benefit_name' => $benefitName,
        'subbenefit' => $row['subbenefit'],
        'description' => $row['description'],
        'keterangan' => $row['keterangan'],
        'qty' => $row['qty'],
        'qty2' => $row['qty2'],
        'qty3' => $row['qty3'],
        'manualValue' => $row['manualValue'],
        'calcValue' => $row['calcValue'],
        'pelaksanaan' => $row['pelaksanaan'],
        'type' => $row['type'],
        'status' => $row['status'],
        'isDeleted' => $row['isDeleted'],
        'note' => $row['note'],
        'updated_at' => $row['updated_at'],
        'redeemable' => $row['redeemable'],
        'subbenefit_group' => $row['subbenefit_group'],
        'subject_benefit' => $row['subject'],
        'countable' => $row['countable'],
        'active_quota' => $activeQuota,
        'satuan' => $row['satuan']
    ];
    
    // Cek duplikat benefit_detail
    $exists = false;
    foreach ($benefitsMap[$benefitId]['benefit_detail'] as $existing) {
        if ($existing['id_benefit_list'] == $row['id_benefit_list']) {
            $exists = true;
            break;
        }
    }
    
    if (!$exists) {
        $benefitsMap[$benefitId]['benefit_detail'][] = $benefitItem;
    }
    
    // Add PK tanpa active_quota (karena quota sudah di benefit)
    $pkExists = false;
    foreach ($benefitsMap[$benefitId]['related_pks'] as $existingPk) {
        if ($existingPk['id'] == $row['pk_id']) {
            $pkExists = true;
            break;
        }
    }
    
    if (!$pkExists) {
        $benefitsMap[$benefitId]['related_pks'][] = [
            'id' => $row['pk_id'],
            'benefit_id' => $row['benefit_id'],
            'no_pk' => $row['no_pk'],
            'start_at' => $row['start_at'],
            'expired_at' => $row['expired_at'],
            'program' => $row['program']
            // ❌ HAPUS active_quota dari sini
        ];
    }
}

// Convert map to array
$responseData['benefits'] = array_values($benefitsMap);

jsonResponse('success', 'Data retrieved successfully', $responseData);
?>