<?php
/**
 * Patch untuk WS_PSB_BAITUL_QURAN/index.php
 * -------------------------------------------------
 * Tambahkan 2 method ke switch ($metode):
 *   - GetTagihanBelumLunas
 *   - ManualBayar
 *
 * Lalu copy fungsi getTagihanBelumLunas() dan manualBayar() di bawah
 * ke file index.php WS (setelah fungsi cekTagihan / cekPaid).
 *
 * Alur sama konsepnya dengan Manual Pembayaran di
 * Pekanbaru_Baitul_Quran_Sikeu (BuilderPaymentCash + fallback update scctbill/sccttran).
 */

function getTagihanBelumLunas(): void
{
    try {
        $input = file_get_contents("php://input");
        $arrToken = json_decode($input, true);
        $token = $arrToken["token"];
        $jwt = new JWT();
        $key = $_ENV['JWT_KEY'];
        $decodeJwt = $jwt->decode($token, new Key($key, 'HS256'));
        $arrayJwt = json_decode(json_encode($decodeJwt), true);

        $dbData['host'] = $_ENV['DB_HOST'] ?? '127.0.0.1';
        $dbData['user'] = $_ENV['DB_USERNAME'] ?? 'root';
        $dbData['pass'] = $_ENV['DB_PASSWORD'] ?? '';
        $dbData['port'] = $_ENV['DB_PORT'] ?? '';
        $dbData['name'] = $_ENV['DB_DATABASE'] ?? 'test';

        $conn = new conn();
        $pdo = $conn->DBConnect($dbData);

        if (empty($arrayJwt['nomor_pendaftaran'])) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => "nomor_pendaftaran wajib"]);
            exit;
        }

        $siswa = $pdo->prepare("
            SELECT * FROM scctcust
            WHERE NUM2ND = :nodaft OR NOCUST = :nodaft
            LIMIT 1
        ");
        $siswa->bindParam(":nodaft", $arrayJwt['nomor_pendaftaran']);
        $siswa->execute();
        if ($siswa->rowCount() === 0) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => "Siswa tidak ditemukan di scctcust"]);
            exit;
        }
        $siswa = $siswa->fetch(PDO::FETCH_ASSOC);

        $sql = "
            SELECT
                scctbill.AA,
                scctbill.BILLNM AS NamaTagihan,
                scctbill.BTA AS TahunTagihan,
                scctbill.BILLAC AS PeriodeTagihan,
                scctbill.BILLCD AS KodeTagihan,
                scctbill.BILLAM AS TotalTagihan,
                COALESCE(scctbill.BILLPAID, 0) AS TotalBayar,
                COALESCE(scctbill.PAYMENTLEFT, scctbill.BILLAM - COALESCE(scctbill.BILLPAID, 0)) AS SisaTagihan,
                scctbill.PAIDST AS StatusBayar,
                scctbill.PAIDDT AS TanggalBayar
            FROM scctbill
            WHERE scctbill.CUSTID = :custid
              AND scctbill.PAIDST = 0
              AND COALESCE(scctbill.FSTSBolehBayar, 1) = 1
        ";
        if (!empty($arrayJwt['tahun'])) {
            $sql .= " AND scctbill.BTA = :tahun ";
        }
        $sql .= " ORDER BY scctbill.FUrutan ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->bindParam(":custid", $siswa['CUSTID']);
        if (!empty($arrayJwt['tahun'])) {
            $stmt->bindParam(":tahun", $arrayJwt['tahun']);
        }
        $stmt->execute();
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode(["status" => 200, "data" => $data]);
        exit;
    } catch (\Throwable $th) {
        error_log("[" . date('Y-m-d H:i:s') . "] getTagihanBelumLunas: " . $th->getMessage() . "\n", 3, __DIR__ . "/error.log");
        http_response_code(422);
        header('Content-Type: application/json');
        echo json_encode(["status" => 422, "message" => "Gagal mendapatkan tagihan belum lunas"]);
        exit;
    }
}

function manualBayar(): void
{
    try {
        $input = file_get_contents("php://input");
        $arrToken = json_decode($input, true);
        $token = $arrToken["token"];
        $jwt = new JWT();
        $key = $_ENV['JWT_KEY'];
        $decodeJwt = $jwt->decode($token, new Key($key, 'HS256'));
        $arrayJwt = json_decode(json_encode($decodeJwt), true);

        $dbData['host'] = $_ENV['DB_HOST'] ?? '127.0.0.1';
        $dbData['user'] = $_ENV['DB_USERNAME'] ?? 'root';
        $dbData['pass'] = $_ENV['DB_PASSWORD'] ?? '';
        $dbData['port'] = $_ENV['DB_PORT'] ?? '';
        $dbData['name'] = $_ENV['DB_DATABASE'] ?? 'test';

        $conn = new conn();
        $pdo = $conn->DBConnect($dbData);

        $nodaft = $arrayJwt['nomor_pendaftaran'] ?? null;
        $bank = (string) ($arrayJwt['bank'] ?? '1140000');
        $tanggalDmy = $arrayJwt['tanggal'] ?? date('d-m-Y');
        $tagihanList = $arrayJwt['tagihan'] ?? [];
        $userLabel = (string) ($arrayJwt['user'] ?? 'pmb');

        if (!$nodaft || empty($tagihanList) || !in_array($bank, ['1140000', '1140001', '1140003'], true)) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => "Payload ManualBayar tidak lengkap / bank tidak valid"]);
            exit;
        }

        $dt = DateTime::createFromFormat('d-m-Y', $tanggalDmy) ?: new DateTime();
        $paidAt = $dt->format('Y-m-d H:i:s');
        $paidYmd = $dt->format('Ymd');

        $siswa = $pdo->prepare("SELECT * FROM scctcust WHERE NUM2ND = :n OR NOCUST = :n LIMIT 1");
        $siswa->bindParam(":n", $nodaft);
        $siswa->execute();
        if ($siswa->rowCount() === 0) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => "Siswa tidak ditemukan"]);
            exit;
        }
        $siswa = $siswa->fetch(PDO::FETCH_ASSOC);
        $custId = $siswa['CUSTID'];

        $pdo->beginTransaction();
        $paid = [];

        foreach ($tagihanList as $row) {
            $aa = $row['aa'] ?? null;
            $nominal = (int) ($row['nominal'] ?? 0);
            if (!$aa || $nominal <= 0) {
                $pdo->rollBack();
                http_response_code(422);
                header('Content-Type: application/json');
                echo json_encode(["status" => 422, "message" => "AA / nominal tagihan tidak valid"]);
                exit;
            }

            $billStmt = $pdo->prepare("
                SELECT * FROM scctbill
                WHERE AA = :aa AND CUSTID = :custid AND PAIDST = 0
                LIMIT 1
            ");
            $billStmt->bindParam(":aa", $aa);
            $billStmt->bindParam(":custid", $custId);
            $billStmt->execute();
            $bill = $billStmt->fetch(PDO::FETCH_ASSOC);
            if (!$bill) {
                $pdo->rollBack();
                http_response_code(422);
                header('Content-Type: application/json');
                echo json_encode(["status" => 422, "message" => "Tagihan AA {$aa} tidak ditemukan / sudah lunas"]);
                exit;
            }

            $billAm = (int) $bill['BILLAM'];
            $billPaid = (int) ($bill['BILLPAID'] ?? 0);
            $sisa = max(0, isset($bill['PAYMENTLEFT']) ? (int) $bill['PAYMENTLEFT'] : ($billAm - $billPaid));
            if ($nominal > $sisa) {
                $pdo->rollBack();
                http_response_code(422);
                header('Content-Type: application/json');
                echo json_encode(["status" => 422, "message" => "Nominal melebihi sisa tagihan {$bill['BILLNM']}"]);
                exit;
            }
            if ($nominal < $sisa) {
                // PMB biasanya full pay; cicil ditolak kecuali kolom isINSTALLABLE = 1
                if ((string) ($bill['isINSTALLABLE'] ?? '') !== '1') {
                    $pdo->rollBack();
                    http_response_code(422);
                    header('Content-Type: application/json');
                    echo json_encode(["status" => 422, "message" => "Tagihan {$bill['BILLNM']} harus dibayar lunas"]);
                    exit;
                }
            }

            $builderOk = false;
            try {
                // BuilderPaymentCash(custid, fidbank, users, dateYmd, billcd, aa, nominal)
                $fx = $pdo->prepare("SELECT BuilderPaymentCash(?, ?, ?, ?, ?, ?, ?) AS builder_result");
                $fx->execute([
                    $custId,
                    $bank,
                    $userLabel,
                    $paidYmd,
                    (string) ($bill['BILLCD'] ?? ''),
                    $aa,
                    $nominal,
                ]);
                $res = trim((string) ($fx->fetch(PDO::FETCH_ASSOC)['builder_result'] ?? ''));
                if ($res === 'OK') {
                    $builderOk = true;
                }
            } catch (\Throwable $e) {
                $builderOk = false;
            }

            if (!$builderOk) {
                $newPaid = $billPaid + $nominal;
                $newLeft = max(0, $billAm - $newPaid);
                $lunas = $newLeft <= 0 ? 1 : 0;
                $cicil = (int) ($bill['INSTALLMENT'] ?? 0) + 1;

                $upd = $pdo->prepare("
                    UPDATE scctbill SET
                        BILLPAID = :paid,
                        PAYMENTLEFT = :left,
                        INSTALLMENT = :cicil,
                        PAIDST = :paidst,
                        PAIDDT = :paiddt,
                        FIDBANK = :fidbank,
                        NOREFF = 'MNL'
                    WHERE AA = :aa AND CUSTID = :custid
                ");
                $upd->execute([
                    ':paid' => $newPaid,
                    ':left' => $newLeft,
                    ':cicil' => $cicil,
                    ':paidst' => $lunas,
                    ':paiddt' => $lunas ? $paidAt : null,
                    ':fidbank' => $lunas ? $bank : null,
                    ':aa' => $aa,
                    ':custid' => $custId,
                ]);

                $ins = $pdo->prepare("
                    INSERT INTO sccttran
                        (CUSTID, NOREFF, FIDBANK, TRXDATE, KDCHANNEL, KREDIT, DEBET, METODE, TRANSNO, BILLID, BILLTARGET, INSTALLMENT)
                    VALUES
                        (:custid, :noreff, :fidbank, NOW(), 11, :kredit, :debet, 'CASH', :transno, :billid, :billnm, :cicil)
                ");
                $ins->execute([
                    ':custid' => $custId,
                    ':noreff' => 'TELLER',
                    ':fidbank' => $bank,
                    ':kredit' => $nominal,
                    ':debet' => $nominal,
                    ':transno' => $userLabel,
                    ':billid' => $aa,
                    ':billnm' => $bill['BILLNM'],
                    ':cicil' => $cicil,
                ]);
            }

            $paid[] = [
                'aa' => $aa,
                'nama_tagihan' => $bill['BILLNM'],
                'nominal' => $nominal,
            ];
        }

        $pdo->commit();
        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode(["status" => 200, "message" => "OK", "data" => $paid]);
        exit;
    } catch (\Throwable $th) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("[" . date('Y-m-d H:i:s') . "] manualBayar: " . $th->getMessage() . "\n", 3, __DIR__ . "/error.log");
        http_response_code(422);
        header('Content-Type: application/json');
        echo json_encode(["status" => 422, "message" => "Gagal proses ManualBayar: " . $th->getMessage()]);
        exit;
    }
}

/*
Tambahkan di switch ($metode):

    case 'GetTagihanBelumLunas':
        if (!$token) { ... }
        getTagihanBelumLunas();
        break;
    case 'ManualBayar':
        if (!$token) { ... }
        manualBayar();
        break;
*/
