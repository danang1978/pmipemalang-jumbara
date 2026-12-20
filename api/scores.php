<?php
// ==========================================================================
// API SCORES & ASPEK PENILAIAN KEGIATAN (MULTI-PENILAI & VALIDASI ADMIN KAB)
// ==========================================================================

require_once __DIR__ . '/../includes/functions.php';

$pdo = getPDOConnection();
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

// Jalankan query penilaian dengan pemulihan otomatis jika skema tabel scores/aspek belum lengkap (SQLSTATE 42S22/42S02)
function runWithScoresSchemaRetry(PDO $pdo, callable $fn) {
    try {
        return $fn();
    } catch (\Throwable $e) {
        $msg = $e->getMessage();
        $code = (string)$e->getCode();
        $isSchemaError = (
            $code === '42S22' || $code === '42S02' ||
            strpos($msg, '42S22') !== false || strpos($msg, '42S02') !== false ||
            strpos($msg, '1054') !== false || strpos($msg, '1146') !== false ||
            stripos($msg, 'Unknown column') !== false
        );
        if ($isSchemaError && function_exists('ensureScoresSchema')) {
            ensureScoresSchema($pdo);
            return $fn();
        }
        throw $e;
    }
}

// --------------------------------------------------------------------------
// 1. GET: Ambil Aspek Penilaian per Kegiatan
// --------------------------------------------------------------------------
if ($method === 'GET' && $action === 'event_aspects') {
    $eventId = (int)($_GET['event_id'] ?? 0);
    if (!$eventId) {
        jsonResponse(['error' => 'ID Kegiatan (event_id) wajib disertakan.'], 400);
    }

    $stmt = $pdo->prepare("SELECT * FROM event_aspects WHERE event_id = ? ORDER BY id ASC");
    $stmt->execute([$eventId]);
    jsonResponse($stmt->fetchAll());
}

// --------------------------------------------------------------------------
// 2. POST: Simpan / Edit Aspek Penilaian per Kegiatan
// --------------------------------------------------------------------------
if ($method === 'POST' && $action === 'save_event_aspects') {
    requireUser(['kabupaten', 'admin', 'penilai', 'juri']);
    $input = getJsonInput();

    $eventId = (int)($input['event_id'] ?? 0);
    $aspects = $input['aspects'] ?? [];

    if (!$eventId) {
        jsonResponse(['error' => 'ID Kegiatan wajib diisi.'], 400);
    }

    try {
        runInTransaction($pdo, function($pdo) use ($eventId, $aspects) {
            $stmtDel = $pdo->prepare("DELETE FROM event_aspects WHERE event_id = ?");
            $stmtDel->execute([$eventId]);

            $stmtIns = $pdo->prepare("INSERT INTO event_aspects (event_id, aspect_name, max_score, weight) VALUES (?, ?, ?, ?)");
            foreach ($aspects as $asp) {
                $name = trim($asp['aspect_name'] ?? '');
                $maxScore = (float)($asp['max_score'] ?? 100);
                $weight = (float)($asp['weight'] ?? 1.0);
                if (!empty($name)) {
                    $stmtIns->execute([$eventId, $name, $maxScore, $weight]);
                }
            }
        });
        jsonResponse(['message' => 'Aspek penilaian kegiatan berhasil disimpan!']);
    } catch (\Throwable $e) {
        jsonResponse(['error' => 'Gagal menyimpan aspek penilaian: ' . $e->getMessage()], 500);
    }
}

// --------------------------------------------------------------------------
// 3. GET: Lookup Target (Scan QR Code / Search NIK, Code, Peserta, Unit)
// --------------------------------------------------------------------------
if ($method === 'GET' && $action === 'lookup_target') {
    $user = requireUser(['kabupaten', 'unit', 'panitia', 'admin', 'penilai', 'juri']);
    $q = trim($_GET['q'] ?? $_GET['code'] ?? '');
    $targetType = $_GET['target_type'] ?? 'peserta';

    if ($targetType === 'kontingen') {
        if ($q === '') {
            $stmt = $pdo->query("
                SELECT u.id, u.code, u.name, u.level_category, u.pembina_name, u.id AS unit_id, u.name AS unit_name,
                       (SELECT COUNT(*) FROM participants WHERE unit_id = u.id AND status = 'verified_kabupaten') AS participant_count
                FROM units u
                ORDER BY u.name ASC
                LIMIT 250
            ");
            $units = $stmt->fetchAll();
        } else {
            $stmt = $pdo->prepare("
                SELECT u.id, u.code, u.name, u.level_category, u.pembina_name, u.id AS unit_id, u.name AS unit_name,
                       (SELECT COUNT(*) FROM participants WHERE unit_id = u.id AND status = 'verified_kabupaten') AS participant_count
                FROM units u 
                WHERE u.name LIKE ? OR u.code LIKE ? OR CAST(u.id AS CHAR) = ?
                ORDER BY u.name ASC
                LIMIT 100
            ");
            $stmt->execute(['%' . $q . '%', '%' . $q . '%', $q]);
            $units = $stmt->fetchAll();
        }
        jsonResponse(['target_type' => 'kontingen', 'results' => $units]);
    } else {
        if ($q === '') {
            jsonResponse(['error' => 'Kode atau Kata Kunci Pencarian wajib diisi.'], 400);
        }
        $stmt = $pdo->prepare("
            SELECT p.id, p.code, p.full_name, p.level, p.photo_url, p.unit_id, p.status, u.name AS unit_name, u.level_category
            FROM participants p
            LEFT JOIN units u ON p.unit_id = u.id
            WHERE p.code = ? OR p.nisn = ? OR p.full_name LIKE ?
            ORDER BY p.full_name ASC
            LIMIT 20
        ");
        $stmt->execute([$q, $q, '%' . $q . '%']);
        $participants = $stmt->fetchAll();
        jsonResponse(['target_type' => 'peserta', 'results' => $participants]);
    }
}

// --------------------------------------------------------------------------
// 4. GET: Klasemen Juara Umum PMR (Hanya Kontingen Unit Sekolah: Mula, Madya, Wira)
// Catatan: KSR, TSR, PMI Kab / Markas BUKAN kontingen peserta lomba Jumbara.
// Setiap kegiatan per unit digabungkan (deduplikasi) agar tidak pernah tampil ganda.
// --------------------------------------------------------------------------
if ($method === 'GET' && $action === 'standings') {
    $level = trim($_GET['level'] ?? $_GET['category'] ?? '');

    // Default filter: Hanya kontingen PMR unit sekolah, kecualikan non-kontingen (KSR, TSR, PMI Kab, dll.)
    $where = [
        "(un.level_category LIKE '%Wira%' OR un.level_category LIKE '%Madya%' OR un.level_category LIKE '%Mula%' OR un.level_category LIKE '%PMR%')",
        "(un.name NOT LIKE '%KSR%' AND un.name NOT LIKE '%TSR%' AND un.name NOT LIKE '%PMI Kab%' AND un.name NOT LIKE '%MARKAS%')",
        "(un.level_category NOT LIKE '%KSR%' AND un.level_category NOT LIKE '%TSR%' AND un.level_category NOT LIKE '%PMI%')"
    ];
    $params = [];

    if ($level !== '' && strtoupper($level) !== 'ALL' && strtoupper($level) !== 'PMR') {
        $where[] = "un.level_category LIKE ?";
        $params[] = '%' . $level . '%';
    }

    $whereSql = 'WHERE ' . implode(' AND ', $where);

    $sql = "
        SELECT 
            un.id AS unit_id,
            un.name AS unit_name,
            un.level_category,
            SUM(CASE WHEN s.grade = 'Emas' THEN 1 ELSE 0 END) AS emas,
            SUM(CASE WHEN s.grade = 'Perak' THEN 1 ELSE 0 END) AS perak,
            SUM(CASE WHEN s.grade = 'Perunggu' THEN 1 ELSE 0 END) AS perunggu,
            COUNT(s.id) AS total_lomba,
            COALESCE(ROUND(AVG(s.score_val), 1), 0) AS avg_score,
            COALESCE(ROUND(SUM(s.score_val), 1), 0) AS total_score,
            COALESCE(GROUP_CONCAT(CONCAT(COALESCE(s.branch_name, e.title, 'Kegiatan'), '::', s.score_val, '::', COALESCE(s.category_type, 'Umum')) ORDER BY s.score_val DESC SEPARATOR '||'), '') AS raw_activities
    // 1. Ambil daftar unit kontingen PMR yang memenuhi syarat
    $stmtUnits = $pdo->prepare("
        SELECT un.id AS unit_id, un.name AS unit_name, un.level_category
        FROM units un
        LEFT JOIN scores s ON (un.id = s.unit_id OR (s.unit_id IS NULL AND s.participant_id IN (SELECT id FROM participants WHERE unit_id = un.id)))
        LEFT JOIN events e ON s.event_id = e.id
        $whereSql
        GROUP BY un.id, un.name, un.level_category
        ORDER BY total_score DESC, avg_score DESC, total_lomba DESC, un.name ASC
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $standings = $stmt->fetchAll(PDO::FETCH_ASSOC);
        ORDER BY un.name ASC
    ");
    $stmtUnits->execute($params);
    $units = $stmtUnits->fetchAll(PDO::FETCH_ASSOC);

    foreach ($standings as &$st) {
    if (empty($units)) {
        jsonResponse([]);
    }

    $unitIds = array_map(fn($u) => (int)$u['unit_id'], $units);
    $placeholders = implode(',', array_fill(0, count($unitIds), '?'));

    // 2. Ambil seluruh skor milik unit-unit tersebut (baik langsung via unit_id maupun via participant_id)
    $scores = runWithScoresSchemaRetry($pdo, function() use ($pdo, $placeholders, $unitIds) {
        $stmtScores = $pdo->prepare("
            SELECT
                s.id,
                COALESCE(s.unit_id, p.unit_id) AS resolved_unit_id,
                COALESCE(NULLIF(TRIM(s.branch_name), ''), NULLIF(TRIM(e.title), ''), 'Kegiatan') AS raw_name,
                COALESCE(NULLIF(TRIM(s.category_type), ''), NULLIF(TRIM(e.category), ''), 'Umum') AS category,
                s.score_val,
                s.grade,
                s.status
            FROM scores s
            LEFT JOIN participants p ON s.participant_id = p.id
            LEFT JOIN events e ON s.event_id = e.id
            WHERE COALESCE(s.unit_id, p.unit_id) IN ($placeholders)
            ORDER BY s.id DESC
        ");
        $stmtScores->execute($unitIds);
        return $stmtScores->fetchAll(PDO::FETCH_ASSOC);
    });

    // Helper normalisasi nama kegiatan agar variasi seperti "Pertolongan Pertama" & "Pertolongan Pertama (PP)"
    // atau "Ayo Siaga Bencana" & "Ayo Siaga Bencana (ASB)" dikenali sebagai 1 kegiatan yang sama
    $normalizeActivityKey = function(string $name): string {
        $clean = mb_strtolower(trim($name), 'UTF-8');
        $clean = preg_replace('/\s*\([^)]*\)\s*/u', ' ', $clean);
        $clean = preg_replace('/[^a-z0-9\s]/u', ' ', $clean);
        $clean = preg_replace('/\s+/u', ' ', trim($clean));
        return $clean !== '' ? $clean : mb_strtolower(trim($name), 'UTF-8');
    };

    // 3. Kelompokkan skor per unit -> per kegiatan (canonical key)
    $unitActivitiesMap = [];
    foreach ($scores as $sc) {
        $uid = (int)$sc['resolved_unit_id'];
        $rawName = trim((string)$sc['raw_name']);
        $key = $normalizeActivityKey($rawName);
        $isValidated = in_array(strtolower((string)($sc['status'] ?? '')), ['validated', 'final'], true);

        if (!isset($unitActivitiesMap[$uid][$key])) {
            $unitActivitiesMap[$uid][$key] = [
                'validated' => [],
                'draft' => []
            ];
        }
        $bucket = $isValidated ? 'validated' : 'draft';
        $unitActivitiesMap[$uid][$key][$bucket][] = [
            'name' => $rawName,
            'score' => (float)$sc['score_val'],
            'category' => (string)$sc['category'],
            'grade' => (string)($sc['grade'] ?? '')
        ];
    }

    // 4. Hitung ulang statistik klasemen dari daftar kegiatan yang sudah unik per unit
    $standings = [];
    foreach ($units as $u) {
        $uid = (int)$u['unit_id'];
        $acts = [];
        if (!empty($st['raw_activities'])) {
            $items = explode('||', $st['raw_activities']);
            foreach ($items as $item) {
                $parts = explode('::', $item);
                if (count($parts) >= 2) {
                    $acts[] = [
                        'name' => $parts[0],
                        'score' => (float)$parts[1],
                        'category' => $parts[2] ?? 'Umum'
                    ];
        $emas = 0;
        $perak = 0;
        $perunggu = 0;
        $totalScore = 0.0;

        if (!empty($unitActivitiesMap[$uid])) {
            foreach ($unitActivitiesMap[$uid] as $buckets) {
                // Prioritaskan nilai yang sudah divalidasi/terkunci; gunakan draft hanya jika belum ada nilai tervalidasi
                $chosen = !empty($buckets['validated']) ? $buckets['validated'] : $buckets['draft'];
                if (empty($chosen)) continue;

                // Jika ada beberapa entri tervalidasi untuk kegiatan yang sama (multi-juri / multi-peserta), ambil rata-ratanya
                $sum = 0.0;
                $bestName = $chosen[0]['name'];
                $bestCategory = $chosen[0]['category'];
                foreach ($chosen as $item) {
                    $sum += $item['score'];
                    if (mb_strlen($item['name'], 'UTF-8') > mb_strlen($bestName, 'UTF-8')) {
                        $bestName = $item['name'];
                    }
                }
                $aggScore = round($sum / count($chosen), 1);

                // Tentukan predikat dari skor agregat (atau pertahankan grade jika hanya 1 entri & valid)
                $grade = count($chosen) === 1 && $chosen[0]['grade'] !== ''
                    ? $chosen[0]['grade']
                    : ($aggScore >= 90.0 ? 'Emas' : ($aggScore >= 80.0 ? 'Perak' : ($aggScore >= 70.0 ? 'Perunggu' : 'Peserta')));

                if ($grade === 'Emas') $emas++;
                elseif ($grade === 'Perak') $perak++;
                elseif ($grade === 'Perunggu') $perunggu++;

                $totalScore += $aggScore;
                $acts[] = [
                    'name' => $bestName,
                    'score' => $aggScore,
                    'category' => $bestCategory
                ];
            }
        }
        $st['activities'] = $acts;
        unset($st['raw_activities']);

        usort($acts, function($a, $b) {
            if ($b['score'] <=> $a['score']) return $b['score'] <=> $a['score'];
            return strcmp($a['name'], $b['name']);
        });

        $totalLomba = count($acts);
        $totalScoreRounded = round($totalScore, 1);
        $avgScore = $totalLomba > 0 ? round($totalScore / $totalLomba, 1) : 0;

        $standings[] = [
            'unit_id' => $uid,
            'unit_name' => $u['unit_name'],
            'level_category' => $u['level_category'],
            'emas' => $emas,
            'perak' => $perak,
            'perunggu' => $perunggu,
            'total_lomba' => $totalLomba,
            'avg_score' => $avgScore,
            'total_score' => $totalScoreRounded,
            'activities' => $acts
        ];
    }
    unset($st);

    usort($standings, function($a, $b) {
        return ($b['total_score'] <=> $a['total_score'])
            ?: ($b['avg_score'] <=> $a['avg_score'])
            ?: ($b['total_lomba'] <=> $a['total_lomba'])
            ?: strcmp($a['unit_name'], $b['unit_name']);
    });

    jsonResponse($standings);
}

// --------------------------------------------------------------------------
// 5. POST: Validasi / Finalisasi Nilai (Khusus Admin Kabupaten)
// --------------------------------------------------------------------------
if ($method === 'POST' && $action === 'validate') {
    $user = requireUser(['kabupaten']);
    $input = getJsonInput();
    $scoreId = (int)($input['score_id'] ?? 0);
    $scoreIds = $input['score_ids'] ?? [];
    $eventId = (int)($input['event_id'] ?? 0);

    if (!empty($scoreIds) && is_array($scoreIds)) {
        $inQuery = implode(',', array_map('intval', $scoreIds));
        runWithScoresSchemaRetry($pdo, function() use ($pdo, $inQuery, $user) {
            $stmt = $pdo->prepare("UPDATE scores SET status = 'validated', validated_at = NOW(), validated_by = ? WHERE id IN ($inQuery)");
            $stmt->execute([$user['id']]);
        });
        jsonResponse(['message' => 'Berhasil memvalidasi ' . count($scoreIds) . ' penilaian! Nilai telah terkunci untuk Penilai.']);
    } else if ($eventId > 0) {
        runWithScoresSchemaRetry($pdo, function() use ($pdo, $user, $eventId) {
            $stmt = $pdo->prepare("UPDATE scores SET status = 'validated', validated_at = NOW(), validated_by = ? WHERE event_id = ?");
            $stmt->execute([$user['id'], $eventId]);
        });
        jsonResponse(['message' => 'Berhasil memvalidasi seluruh penilaian untuk kegiatan ini! Nilai telah terkunci.']);
    } else if ($scoreId > 0) {
        runWithScoresSchemaRetry($pdo, function() use ($pdo, $user, $scoreId) {
            $stmt = $pdo->prepare("UPDATE scores SET status = 'validated', validated_at = NOW(), validated_by = ? WHERE id = ?");
            $stmt->execute([$user['id'], $scoreId]);
        });
        jsonResponse(['message' => 'Penilaian berhasil divalidasi dan dikunci! Penilai tidak dapat mengubah nilai ini.']);
    } else {
        jsonResponse(['error' => 'Harap tentukan ID Penilaian atau Kegiatan yang akan divalidasi.'], 400);
    }
}

// --------------------------------------------------------------------------
// 6. POST: Buka Kunci Nilai (Khusus Admin Kabupaten)
// --------------------------------------------------------------------------
if ($method === 'POST' && $action === 'unlock') {
    $user = requireUser(['kabupaten']);
    $input = getJsonInput();
    $scoreId = (int)($input['score_id'] ?? 0);

    if ($scoreId > 0) {
        runWithScoresSchemaRetry($pdo, function() use ($pdo, $scoreId) {
            $stmt = $pdo->prepare("UPDATE scores SET status = 'draft', validated_at = NULL, validated_by = NULL WHERE id = ?");
            $stmt->execute([$scoreId]);
        });
        jsonResponse(['message' => 'Kunci penilaian berhasil dibuka! Penilai kini dapat merevisi nilai ini.']);
    } else {
        jsonResponse(['error' => 'ID Penilaian wajib disertakan.'], 400);
    }
}

// --------------------------------------------------------------------------
// 7. POST: Hapus Nilai (Memeriksa Status Kunci)
// --------------------------------------------------------------------------
if ($method === 'POST' && $action === 'delete') {
    $user = requireUser(['kabupaten', 'penilai', 'juri', 'panitia', 'admin']);
    $input = getJsonInput();
    $scoreId = (int)($input['score_id'] ?? 0);

    if (!$scoreId) {
        jsonResponse(['error' => 'ID Penilaian wajib diisi.'], 400);
    }

    $stmtCheck = $pdo->prepare("SELECT * FROM scores WHERE id = ?");
    $stmtCheck->execute([$scoreId]);
    $existing = $stmtCheck->fetch();

    if (!$existing) {
        jsonResponse(['error' => 'Data penilaian tidak ditemukan.'], 404);
    }

    if (($existing['status'] === 'validated' || $existing['status'] === 'final') && $user['role'] !== 'kabupaten') {
        jsonResponse(['error' => 'Gagal Menghapus: Penilaian ini telah divalidasi/difinalkan oleh Admin Kabupaten dan sudah TERKUNCI.'], 403);
    }

    $stmtDel = $pdo->prepare("DELETE FROM scores WHERE id = ?");
    $stmtDel->execute([$scoreId]);
    jsonResponse(['message' => 'Data penilaian berhasil dihapus.']);
}

// --------------------------------------------------------------------------
// 8. GET: Daftar Skor
// --------------------------------------------------------------------------
if ($method === 'GET') {
    $unitId = (int)($_GET['unit_id'] ?? 0);
    $eventId = (int)($_GET['event_id'] ?? 0);
    $branchName = trim($_GET['branch_name'] ?? '');
    $category = trim($_GET['category'] ?? '');
    $status = trim($_GET['status'] ?? '');
    $all = isset($_GET['all']) && ($_GET['all'] === 'true' || $_GET['all'] === '1');
    $limit = max(1, min(1000, (int)($_GET['limit'] ?? 500)));
    $page = max(1, (int)($_GET['page'] ?? 1));
    $offset = ($page - 1) * $limit;

    $where = [];
    $params = [];
    if ($unitId) {
        $where[] = "(s.unit_id = ? OR p.unit_id = ?)";
        $params[] = $unitId;
        $params[] = $unitId;
    }
    if ($eventId) {
        $where[] = "s.event_id = ?";
        $params[] = $eventId;
    }
    if ($branchName !== '') {
        $where[] = "s.branch_name = ?";
        $params[] = $branchName;
    }
    if ($category !== '') {
        $where[] = "s.category_type = ?";
        $params[] = $category;
    }
    if ($status !== '') {
        if ($status === 'validated' || $status === 'final') {
            $where[] = "s.status IN ('validated', 'final')";
        } else {
            $where[] = "(s.status IS NULL OR s.status = '' OR s.status = ?)";
            $params[] = $status;
        }
    }

    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $limitSql = $all ? '' : "LIMIT $limit OFFSET $offset";
    $scores = runWithScoresSchemaRetry($pdo, function() use ($pdo, $whereSql, $params, $limitSql) {
        $stmt = $pdo->prepare("
            SELECT s.*, COALESCE(un.name, un_p.name, '-') AS unit_name,
                   p.full_name AS participant_name, p.code AS participant_code,
                   e.title AS event_title, e.category AS event_category,
                   u_eval.username AS evaluator_username
            FROM scores s 
            LEFT JOIN units un ON s.unit_id = un.id 
            LEFT JOIN participants p ON s.participant_id = p.id 
            LEFT JOIN units un_p ON p.unit_id = un_p.id
            LEFT JOIN events e ON s.event_id = e.id
            LEFT JOIN users u_eval ON s.evaluator_user_id = u_eval.id
            $whereSql 
            ORDER BY s.id DESC
            $limitSql
        ");
        $stmt->execute($params);
        return $stmt->fetchAll();
    });

    if (!empty($scores)) {
        $scoreIds = array_column($scores, 'id');
        $aspectMap = [];
        
        // Batch query in chunks of 200 to safely avoid SQL placeholder limits
        $chunks = array_chunk($scoreIds, 200);
        foreach ($chunks as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmtAspects = $pdo->prepare("
                SELECT sad.score_id, sad.score_val, ea.aspect_name, ea.max_score 
                FROM score_aspect_details sad
                JOIN event_aspects ea ON sad.aspect_id = ea.id
                WHERE sad.score_id IN ($placeholders)
            ");
            $stmtAspects->execute($chunk);
            while ($row = $stmtAspects->fetch()) {
                $aspectMap[$row['score_id']][] = [
                    'score_val' => $row['score_val'],
                    'aspect_name' => $row['aspect_name'],
                    'max_score' => $row['max_score']
                ];
            }
        }
        foreach ($scores as &$score) {
            $score['aspect_details'] = $aspectMap[$score['id']] ?? [];
        }
        unset($score);
    }

    jsonResponse($scores);
}

// --------------------------------------------------------------------------
// 9. POST: Submit / Edit Penilaian (Banyak Penilai & Proteksi Kunci Admin Kab)
// --------------------------------------------------------------------------
if ($method === 'POST') {
    $user = requireUser(['kabupaten', 'penilai', 'juri', 'admin']);
    $input = getJsonInput();

    $scoreId = !empty($input['id']) ? (int)$input['id'] : (!empty($input['score_id']) ? (int)$input['score_id'] : 0);
    $eventId = !empty($input['event_id']) ? (int)$input['event_id'] : null;
    $unitId = (int)($input['unit_id'] ?? 0);
    $participantId = !empty($input['participant_id']) ? (int)$input['participant_id'] : null;
    $targetType = $input['target_type'] ?? ($participantId ? 'peserta' : 'kontingen');
    $cat = $input['category_type'] ?? 'Jumpa';
    $branch = trim($input['branch_name'] ?? '');
    $level = $input['pmr_level'] ?? 'Wira';
    $judgeName = trim($input['judge_name'] ?? ($user['full_name'] ?? ($user['username'] ?? 'Penilai PMI')));
    $notes = trim($input['notes'] ?? '');
    $aspectScores = $input['aspect_scores'] ?? [];

    if (!$unitId || !$branch) {
        jsonResponse(['error' => 'Unit/Kontingen dan Cabang Lomba/Kegiatan wajib diisi.'], 400);
    }

    // Checking validation status if updating existing score
    if ($scoreId > 0) {
        $existingStatus = runWithScoresSchemaRetry($pdo, function() use ($pdo, $scoreId) {
            $stmtChk = $pdo->prepare("SELECT status FROM scores WHERE id = ?");
            $stmtChk->execute([$scoreId]);
            return $stmtChk->fetchColumn();
        });

        if (($existingStatus === 'validated' || $existingStatus === 'final') && $user['role'] !== 'kabupaten') {
            jsonResponse([
                'error' => 'Akses Ditolak: Penilaian ini telah DIVALIDASI / DIFINALKAN oleh Admin Kabupaten dan sudah TERKUNCI. Perubahan nilai hanya dapat dilakukan oleh Admin Kabupaten.'
            ], 403);
        }
    }

    // Calculate score value
    $totalScore = 0.0;
    if (!empty($aspectScores) && is_array($aspectScores)) {
        foreach ($aspectScores as $aspId => $val) {
            $totalScore += (float)$val;
        }
    } else {
        $totalScore = (float)($input['score_val'] ?? 0);
    }

    if ($totalScore <= 0) {
        jsonResponse(['error' => 'Nilai kegiatan harus lebih besar dari 0.'], 400);
    }

    // Determine Grade based on score
    $grade = 'Peserta';
    if ($totalScore >= 90.0) $grade = 'Emas';
    else if ($totalScore >= 80.0) $grade = 'Perak';
    else if ($totalScore >= 70.0) $grade = 'Perunggu';

    try {
        $savedScoreId = runWithScoresSchemaRetry($pdo, function() use (
            $pdo, $scoreId, $eventId, $unitId, $participantId, $targetType,
            $cat, $branch, $level, $totalScore, $grade, $judgeName,
            $notes, $user, $aspectScores
        ) {
            return runInTransaction($pdo, function($pdo) use (
                $scoreId, $eventId, $unitId, $participantId, $targetType,
                $cat, $branch, $level, $totalScore, $grade, $judgeName,
                $notes, $user, $aspectScores
            ) {
                $curScoreId = $scoreId;
                if ($curScoreId > 0) {
                    $stmt = $pdo->prepare("
                        UPDATE scores SET 
                        event_id = ?, unit_id = ?, participant_id = ?, target_type = ?, 
                        category_type = ?, branch_name = ?, pmr_level = ?, score_val = ?, 
                        grade = ?, judge_name = ?, notes = ?, evaluator_user_id = ?
                        WHERE id = ?
                    ");
                    $stmt->execute([
                        $eventId, $unitId, $participantId, $targetType,
                        $cat, $branch, $level, $totalScore,
                        $grade, $judgeName, $notes, $user['id'], $curScoreId
                    ]);
                } else {
                    $stmt = $pdo->prepare("
                        INSERT INTO scores 
                        (event_id, unit_id, participant_id, target_type, category_type, branch_name, pmr_level, score_val, grade, judge_name, notes, evaluator_user_id, status)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft')
                    ");
                    $stmt->execute([
                        $eventId, $unitId, $participantId, $targetType,
                        $cat, $branch, $level, $totalScore,
                        $grade, $judgeName, $notes, $user['id']
                    ]);
                    $curScoreId = (int)$pdo->lastInsertId();
                }

                // Save aspect breakdown
                if (!empty($aspectScores) && is_array($aspectScores)) {
                    $pdo->prepare("DELETE FROM score_aspect_details WHERE score_id = ?")->execute([$curScoreId]);
                    $stmtAsp = $pdo->prepare("INSERT INTO score_aspect_details (score_id, aspect_id, score_val) VALUES (?, ?, ?)");
                    foreach ($aspectScores as $aspId => $val) {
                        $stmtAsp->execute([$curScoreId, (int)$aspId, (float)$val]);
                    }
                }

                return $curScoreId;
            });
        });

        jsonResponse([
            'message' => 'Penilaian kegiatan berhasil disimpan oleh ' . htmlspecialchars($judgeName) . '! Medali: ' . $grade,
            'score_id' => $savedScoreId,
            'score_val' => $totalScore,
            'grade' => $grade
        ]);
    } catch (\Throwable $e) {
        $errMsg = $e->getMessage();
        if (strpos($errMsg, '1213') !== false || stripos($errMsg, 'deadlock') !== false) {
            $userMsg = 'Sistem sedang memproses banyak input nilai secara bersamaan. Silakan tekan tombol simpan nilai sekali lagi.';
        } else {
            $userMsg = 'Gagal menyimpan penilaian: ' . $errMsg;
        }
        jsonResponse(['error' => $userMsg], 500);
    }
}

jsonResponse(['error' => 'Action tidak ditemukan.'], 404);
