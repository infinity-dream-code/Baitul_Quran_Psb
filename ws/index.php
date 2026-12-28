<?php
error_reporting(E_ALL);
ini_set("display_errors", 1);

date_default_timezone_set("Asia/Jakarta");

require './src/jwt/JWT.php';
require './src/jwt/Key.php';
//require './src/jwt/ExpiredException.php';
require './src/jwt/SignatureInvalidException.php';
//require './src/jwt/BeforeValidException.php';

require "./config/DbClass.php";
require "./config/conn.php";
require "./Validator.php";

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

function loadEnv($path): bool
{
    if (!file_exists($path)) {
        error_log(
            "[" . date('Y-m-d H:i:s') . "] ENVIRONMENT NOT FOUND!\n",
            3, // append mode
            __DIR__ . "/error.log"
        );

        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode([
            "status" => 500,
            "message" => "Terjadi kesalahan pada server, silahakan coba lagi nanti. Jika kesalahan masih terus muncul, silahkan hubungi administrator."
        ]);
        exit;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (str_starts_with(trim($line), '#')) {
            continue;
        }

        list($name, $value) = explode('=', $line, 2);
        $name = trim($name);
        $value = trim($value);

        $value = trim($value, '"\'');

        putenv("$name=$value");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
    return true;
}

loadEnv(__DIR__ . '/.env');


$input = file_get_contents("php://input");
$arrToken = json_decode($input, true);
$metode = $arrToken["method"] ?? null;
$token = $arrToken["token"] ?? null;

function createTagihan(): void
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

        $conn = new conn(); //connect to database
        $pdo = $conn->DBConnect($dbData);

        $pdo->beginTransaction();

        $errors = [];

        if (!isset($arrayJwt['siswa'])) {
            $errors[] = "data 'siswa' tidak boleh kosong";
        }

        if (!isset($arrayJwt['tagihan'])) {
            $errors[] = "data 'tagihan' todak boleh kosong";
        } elseif (!isset($arrayJwt['tagihan']['detail_tagihan'])) {
            $errors[] = " data 'detail_tagihan' tidak boleh kosing";
        }

        if (!empty($errors)) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => implode(', ', $errors)]);
            exit;
        }

        $siswa = $arrayJwt['siswa'];
        $tagihan = $arrayJwt['tagihan'];
        $tagihan_detail = $arrayJwt['tagihan']['detail_tagihan'];

        $rules = [
            'nama_siswa' => 'required|max:100',
            'nomor_pendaftaran' => 'required|100',
            "id_sekolah" => 'nullable', //CODE01
            "yayasan" => 'nullable', //DESC01
            "unit" => 'nullable', //CODE02
            "kelas" => 'nullable', //DESC02
            "id_kelas" => 'nullable', //CODE03
            "jenjang" => 'nullable', //DESC03
            "tahun_akademik" => 'required', //DESC04
            "alamat_rumah" => 'required' //DESC05
        ];

        $validator = Validator::make($arrayJwt['siswa'], $rules);

        if ($validator->fails()) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => $validator->firstError()]);
            exit;
        }

        $rulesTaighan = [
            'periode' => 'required|regex:/^\d{4}(0[1-9]|1[0-2])$/',
            'nama_tagihan' => 'required',
            'tahun_akademik' => 'required',
            'detail_tagihan' => 'required|array|min:1',
        ];

        $validator = Validator::make($tagihan, $rulesTaighan);

        if ($validator->fails()) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => $validator->firstError()]);
            exit;
        }

        $rulesDetailTagihan = [
            "kode_tagihan" => "required",
            "nominal" => "required|numeric"
        ];

        foreach ($tagihan_detail as $detail) {
            $validator = Validator::make($detail, $rulesDetailTagihan);

            if ($validator->fails()) {
                http_response_code(422);
                header('Content-Type: application/json');
                echo json_encode(["status" => 422, "message" => $validator->firstError()]);
                exit;
            }
        }

        $existingSiswa = $pdo->prepare(
            "SELECT * FROM scctcust 
            WHERE NOCUST = :nomor_pendaftaran 
            OR  NUM2ND = :nomor_pendaftaran 
            LIMIT 1"
        );

        $existingSiswa->bindParam(":nomor_pendaftaran", $siswa['nomor_pendaftaran']);
        $existingSiswa->execute();
        if ($existingSiswa->rowCount() == 1) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => "Siswa dengan nomor pendaftaran atau nomor induk " . $siswa['nomor_pendaftaran'] . " sudah ada"]);
            exit;
        }

        $cust = $pdo->prepare(
            "insert into scctcust (NMCUST,NUM2ND,CODE01,DESC01,CODE02,DESC02,CODE03,DESC03,CODE04,DESC04,CODE05,DESC05) 
                values (:nama_siswa, :nomor_pendaftaran, :CODE01, :DESC01, :CODE02, :DESC02, :CODE03, :DESC03, :CODE04, :DESC04, :CODE05, :DESC05)"
        );

        $cust->bindParam(":nama_siswa", $siswa['nama_siswa']);
        $cust->bindParam(":nomor_pendaftaran", $siswa['nomor_pendaftaran']);
        $cust->bindParam(":CODE01", $siswa['id_sekolah']);
        $cust->bindParam(":DESC01", $siswa['yayasan']);
        $cust->bindParam(":CODE02", $siswa['unit']);
        $cust->bindParam(":DESC02", $siswa['kelas']);
        $cust->bindParam(":CODE03", $siswa['id_kelas']);
        $cust->bindParam(":DESC03", $siswa['jenjang']);
        $cust->bindValue(":CODE04", '004');
        $cust->bindParam(":DESC04", $siswa['tahun_akademik']);
        $cust->bindValue(":CODE05", '005');
        $cust->bindParam(":DESC05", $siswa['alamat_rumah']);
        $cust->execute();

        $cust_id = $pdo->lastInsertId();

        $existingTagihanPertama = $pdo->prepare("
            select CUSTID, FUrutan, BILLAC, BILLCD from scctbill where CUSTID = :custid ORDER BY FUrutan DESC LIMIT 1
        ");

        $existingTagihanPertama->bindParam(":custid", $cust_id);
        $existingTagihanPertama->execute();
        $existingTagihanPertama = $existingTagihanPertama->fetch(PDO::FETCH_ASSOC);

        $urut = $existingTagihanPertama ? $existingTagihanPertama['FUrutan'] + 1 : 1;
        $billCD = date('Y') . '/i' . date('m') . '-' . ($urut + 1);

        $newTagihan = $pdo->prepare(
            "insert into scctbill (CUSTID,BILLCD,BILLAC,BILLNM,BILLAM,PAIDST,FUrutan,FTGLTagihan, FSTSBolehBayar,BTA)
             values (:CUSTID, :BILLCD, :BILLAC, :BILLNM, :BILLAM, :PAIDST, :FUrutan, :FTGLTagihan, :FSTSBolehBayar, :BTA)"
        );

        $newTagihan->bindParam(":CUSTID", $cust_id);
        $newTagihan->bindParam(":BILLCD", $billCD);
        $newTagihan->bindParam(":BILLAC", $tagihan['periode']);
        $newTagihan->bindParam(":BILLNM", $tagihan['nama_tagihan']);
        $newTagihan->bindValue(":BILLAM", 0);
        $newTagihan->bindValue(":PAIDST", 0);
        $newTagihan->bindValue(":FSTSBolehBayar", 1);
        $newTagihan->bindValue(":FTGLTagihan", date('Y-m-d H:i:s'));
        $newTagihan->bindParam(":FUrutan", $urut);
        $newTagihan->bindParam(":BTA", $tagihan['tahun_akademik']);
        $newTagihan->execute();

        $tagihan_id = $pdo->lastInsertId();

        foreach ($tagihan_detail as $detail) {
            $newDetailTagihan = $pdo->prepare("
                    insert into scctbill_detail (KodePost,BILLAM,CUSTID,tahun,periode,BILLCD) 
                    values (:KodePost,:BILLAM,:CUSTID,:tahun,:periode,:BILLCD)
                    ");

            $tahun = substr($tagihan['periode'], 0, 4);
            $bulan = substr($tagihan['periode'], 4, 2);

            $newDetailTagihan->bindParam(":KodePost", $detail['kode_tagihan']);
            $newDetailTagihan->bindParam(":BILLAM", $detail['nominal']);
            $newDetailTagihan->bindParam(":CUSTID", $cust_id);
            $newDetailTagihan->bindParam(":tahun", $tahun);
            $newDetailTagihan->bindParam(":periode", $bulan);
            $newDetailTagihan->bindParam(":BILLCD", $billCD);
            $newDetailTagihan->execute();

            $updateTagihan = $pdo->prepare("UPDATE scctbill SET BILLAM = BILLAM + :BILLAM, PAYMENTLEFT = BILLAM + :BILLAM2 - COALESCE(BILLPAID, 0) WHERE AA = :id");
            $updateTagihan->bindParam(":BILLAM", $detail['nominal']);
            $updateTagihan->bindParam(":BILLAM2", $detail['nominal']);
            $updateTagihan->bindParam(":id", $tagihan_id);
            $updateTagihan->execute();
        }
        $pdo->commit();
        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode(["status" => 200, "message" => "Sukses menambah data siswa baru"]);
        exit;

    } catch (\Throwable $th) {
        $pdo->rollBack();
        error_log(
            "[" . date('Y-m-d H:i:s') . "]  createTagihan: " . $th->getMessage() . " in " . $th->getFile() . ":" . $th->getLine() . "\n",
            3, // append mode
            __DIR__ . "/error.log"
        );

        $errMessage = $th->getMessage() ?? "error";
        http_response_code(422);
        header('Content-Type: application/json');
        echo json_encode(["status" => 422, "message" => "Gagal menyimpan data"]);
        exit;
    }
}

function createTagihanBulk(): void
{
    try {
        $input = file_get_contents("php://input");
        $arrToken = json_decode($input, true);
        $token = $arrToken["token"];
        $jwt = new JWT();
        $key = $_ENV['JWT_KEY'];
        $decodeJwt = $jwt->decode($token, new Key($key, 'HS256'));
        $arrayJwt = json_decode(json_encode($decodeJwt), true);


        if (!array_key_exists("data", $arrayJwt) || !is_array($arrayJwt["data"]) || empty($arrayJwt["data"])) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => "data tidak boleh kosong, dan berisi setidaknya satu siswa!"]);
            exit;
        }

        $dbData['host'] = $_ENV['DB_HOST'] ?? '127.0.0.1';
        $dbData['user'] = $_ENV['DB_USERNAME'] ?? 'root';
        $dbData['pass'] = $_ENV['DB_PASSWORD'] ?? '';
        $dbData['port'] = $_ENV['DB_PORT'] ?? '';
        $dbData['name'] = $_ENV['DB_DATABASE'] ?? 'test';

        $conn = new conn(); //connect to database
        $pdo = $conn->DBConnect($dbData);

        $pdo->beginTransaction();

        $errors = [];
        foreach ($arrayJwt['data'] as $item) {
            if (!isset($item['siswa'])) {
                $errors[] = "Data 'siswa' tidak boleh kosong";
            }

            if (!isset($item['tagihan'])) {
                $errors[] = "Data 'tagihan' todak boleh kosong";
            } elseif (!isset($item['tagihan']['detail_tagihan'])) {
                $errors[] = "Data 'detail_tagihan' tidak boleh kosing";
            }

            if (!empty($errors)) {
                http_response_code(422);
                header('Content-Type: application/json');
                echo json_encode(["status" => 422, "message" => implode(', ', $errors)]);
                exit;
            }

            $siswa = $item['siswa'];
            $tagihan = $item['tagihan'];
            $tagihan_detail = $item['tagihan']['detail_tagihan'];

            $rules = [
                'nomor_pendaftaran' => 'required|100',
            ];

            $validator = Validator::make($siswa, $rules);

            if ($validator->fails()) {
                http_response_code(422);
                header('Content-Type: application/json');
                echo json_encode(["status" => 422, "message" => $validator->firstError()]);
                exit;
            }

            $rulesTaighan = [
                'periode' => 'required|regex:/^\d{4}(0[1-9]|1[0-2])$/',
                'nama_tagihan' => 'required',
                'tahun_akademik' => 'required',
                'detail_tagihan' => 'required|array|min:1',
            ];

            $validator = Validator::make($tagihan, $rulesTaighan);

            if ($validator->fails()) {
                http_response_code(422);
                header('Content-Type: application/json');
                echo json_encode(["status" => 422, "message" => $validator->firstError()]);
                exit;
            }

            $rulesDetailTagihan = [
                "kode_tagihan" => "required",
                "nominal" => "required|numeric"
            ];

            foreach ($tagihan_detail as $detail) {
                $validator = Validator::make($detail, $rulesDetailTagihan);

                if ($validator->fails()) {
                    http_response_code(422);
                    header('Content-Type: application/json');
                    echo json_encode(["status" => 422, "message" => $validator->firstError()]);
                    exit;
                }
            }

            $existingSiswa = $pdo->prepare(
                "SELECT * FROM scctcust 
            WHERE NUM2ND = :nomor_pendaftaran
            LIMIT 1"
            );

            $existingSiswa->bindParam(":nomor_pendaftaran", $siswa['nomor_pendaftaran']);
            $existingSiswa->execute();

            $existingSiswa = $existingSiswa->fetch(PDO::FETCH_ASSOC);
            if (!$existingSiswa) {
                http_response_code(422);
                header('Content-Type: application/json');
                echo json_encode(["status" => 422, "message" => "Siswa dengan nomor pendaftaran atau nomor induk " . $siswa['nomor_pendaftaran'] . " tidak ada"]);
                exit;
            }

            $existingTagihanPertama = $pdo->prepare("
            select CUSTID, FUrutan, BILLAC, BILLCD from scctbill where CUSTID = :custid ORDER BY FUrutan DESC LIMIT 1
        ");

            $existingTagihanPertama->bindParam(":custid", $existingSiswa['CUSTID']);
            $existingTagihanPertama->execute();
            $existingTagihanPertama = $existingTagihanPertama->fetch(PDO::FETCH_ASSOC);

            $urut = $existingTagihanPertama ? $existingTagihanPertama['FUrutan'] + 1 : 1;
            $billCD = date('Y') . '/i' . date('m') . '-' . ($urut + 1);

            $newTagihan = $pdo->prepare(
                "insert into scctbill (CUSTID,BILLCD,BILLAC,BILLNM,BILLAM,PAIDST,FUrutan,FTGLTagihan, FSTSBolehBayar,BTA)
             values (:CUSTID, :BILLCD, :BILLAC, :BILLNM, :BILLAM, :PAIDST, :FUrutan, :FTGLTagihan, :FSTSBolehBayar, :BTA)"
            );

            $newTagihan->bindParam(":CUSTID", $existingSiswa['CUSTID']);
            $newTagihan->bindParam(":BILLCD", $billCD);
            $newTagihan->bindParam(":BILLAC", $tagihan['periode']);
            $newTagihan->bindParam(":BILLNM", $tagihan['nama_tagihan']);
            $newTagihan->bindValue(":BILLAM", 0);
            $newTagihan->bindValue(":PAIDST", 0);
            $newTagihan->bindValue(":FSTSBolehBayar", 1);
            $newTagihan->bindValue(":FTGLTagihan", date('Y-m-d H:i:s'));
            $newTagihan->bindParam(":FUrutan", $urut);
            $newTagihan->bindParam(":BTA", $tagihan['tahun_akademik']);
            $newTagihan->execute();

            $tagihan_id = $pdo->lastInsertId();

            foreach ($tagihan_detail as $detail) {
                $newDetailTagihan = $pdo->prepare("
                    insert into scctbill_detail (KodePost,BILLAM,CUSTID,tahun,periode,BILLCD) 
                    values (:KodePost,:BILLAM,:CUSTID,:tahun,:periode,:BILLCD)
                    ");

                $tahun = substr($tagihan['periode'], 0, 4);
                $bulan = substr($tagihan['periode'], 4, 2);

                $newDetailTagihan->bindParam(":KodePost", $detail['kode_tagihan']);
                $newDetailTagihan->bindParam(":BILLAM", $detail['nominal']);
                $newDetailTagihan->bindParam(":CUSTID", $existingSiswa['CUSTID']);
                $newDetailTagihan->bindParam(":tahun", $tahun);
                $newDetailTagihan->bindParam(":periode", $bulan);
                $newDetailTagihan->bindParam(":BILLCD", $billCD);
                $newDetailTagihan->execute();

                $updateTagihan = $pdo->prepare("UPDATE scctbill SET BILLAM = BILLAM + :BILLAM, PAYMENTLEFT = BILLAM + :BILLAM2 - COALESCE(BILLPAID, 0) WHERE AA = :id");
                $updateTagihan->bindParam(":BILLAM", $detail['nominal']);
                $updateTagihan->bindParam(":BILLAM2", $detail['nominal']);
                $updateTagihan->bindParam(":id", $tagihan_id);
                $updateTagihan->execute();
            }
        }

        $pdo->commit();
        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode(["status" => 200, "message" => "Sukses menambah tagihan baru"]);
        exit;

    } catch (\Throwable $th) {
        $pdo->rollBack();
        error_log(
            "[" . date('Y-m-d H:i:s') . "]  createTagihan: " . $th->getMessage() . " in " . $th->getFile() . ":" . $th->getLine() . "\n",
            3, // append mode
            __DIR__ . "/error.log"
        );

        $errMessage = $th->getMessage() ?? "error";
        http_response_code(422);
        header('Content-Type: application/json');
        echo json_encode(["status" => 422, "message" => "Gagal menyimpan data"]);
        exit;
    }
}

function cekTagihan(): void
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

        $conn = new conn(); //connect to database
        $pdo = $conn->DBConnect($dbData);

        $rules = [
            'nomor_pendaftaran' => 'required',
        ];

        $validator = Validator::make($arrayJwt, $rules);

        if ($validator->fails()) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => $validator->firstError()]);
            exit;
        }

        $siswa = $pdo->prepare("
            select * from scctcust where NUM2ND = :nomor_pendaftaran LIMIT 1
        ");

        $siswa->bindParam(":nomor_pendaftaran", $arrayJwt['nomor_pendaftaran']);
        $siswa->execute();
        if ($siswa->rowCount() == 0) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => "Siswa dengan nomor pendaftaran " . $arrayJwt['nomor_pendaftaran'] . " tidak ditemukan"]);
            exit;
        }

        $siswa = $siswa->fetch(PDO::FETCH_ASSOC);

        $tagihanSiswa = $pdo->prepare("
            select scctbill.AA,
                   scctbill.BILLNM as NamaTagihan, 
                   scctbill.BTA as TahunTagihan,
                   scctbill.BILLAC as PeriodeTagihan,
                   scctbill.BILLCD as KodeTagihan,
                   scctbill.BILLAM as TotalTagihan,
                   COALESCE(scctbill.BILLPAID, 0) as TotalBayar,
                   GREATEST(scctbill.BILLAM - COALESCE(scctbill.BILLPAID, 0), 0) as SisaTagihan,
                   scctbill.PAIDST as StatusBayar,
                   scctbill.PAIDDT as TanggalBayar
            from scctbill where CUSTID = :custid ORDER BY FUrutan ASC
        ");

        $tagihanSiswa->bindParam(":custid", $siswa['CUSTID']);
        $tagihanSiswa->execute();
        $tagihanSiswa = $tagihanSiswa->fetchAll(PDO::FETCH_ASSOC);

        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode(["status" => 200, "data" => $tagihanSiswa]);
        exit;
    } catch (\Throwable $th) {
        error_log(
            "[" . date('Y-m-d H:i:s') . "] cekTagihan: " . $th->getMessage() . " in " . $th->getFile() . ":" . $th->getLine() . "\n",
            3, // append mode
            __DIR__ . "/error.log"
        );

        $errMessage = $th->getMessage() ?? "error";
        http_response_code(422);
        header('Content-Type: application/json');
        echo json_encode(["status" => 422, "message" => "Gagal mendapatkan data tagihan"]);
        exit;
    }
}

function cekPaid(): void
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

        $rules = [
            'nomor_pendaftaran' => 'required|array|min:1',
            'nama_tagihan' => 'required',
        ];

        $validator = Validator::make($arrayJwt, $rules);

        if ($validator->fails()) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => $validator->firstError()]);
            exit;
        }

        foreach ($arrayJwt['nomor_pendaftaran'] as $item) {
            if (!is_numeric($item)) {
                http_response_code(422);
                header('Content-Type: application/json');
                echo json_encode(["status" => 422, "message" => "Nomor Pendaftaran : $item tidak valid"]);
                exit;
            }
        }
        $nodafts = [];

        foreach ($arrayJwt['nomor_pendaftaran'] as $i => $id) {
            $nodafts[] = ":nodaft$i";
        }

        $tagihan = $pdo->prepare("
            select 
                scctcust.NUM2ND as NomorPendaftaran,
                scctcust.NMCUST as NamaSiswa,
                scctcust.CODE02 as Unit,
                scctcust.DESC02 as Kelas,
                scctbill.BILLNM as NamaTagihan, 
                scctbill.BTA as TahunTagihan,
                scctbill.BILLAC as PeriodeTagihan,
                scctbill.BILLCD as KodeTagihan, 
                scctbill.PAIDST as StatusBayar,
                scctbill.PAIDDT as TanggalBayar
            from scctbill 
            left join scctcust on scctbill.CUSTID = scctcust.CUSTID 
            where scctbill.BILLNM = :nama_tagihan
            and NUM2ND in (". implode(',', $nodafts) .") 
            and scctbill.PAIDST = 1
        ");

        foreach ($arrayJwt['nomor_pendaftaran'] as $i => $id) {
            $tagihan->bindValue(":nodaft$i", $id, PDO::PARAM_INT);
        }

        $tagihan->bindParam(":nama_tagihan", $arrayJwt['nama_tagihan']);
        $tagihan->execute();
        $tagihan = $tagihan->fetchAll(PDO::FETCH_ASSOC);

        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode(["status" => 200, "data" => $tagihan]);
        exit;
    } catch (\Throwable $th) {
        error_log(
            "[" . date('Y-m-d H:i:s') . "] cekTagihan: " . $th->getMessage() . " in " . $th->getFile() . ":" . $th->getLine() . "\n",
            3, // append mode
            __DIR__ . "/error.log"
        );

        $errMessage = $th->getMessage() ?? "error";
        http_response_code(422);
        header('Content-Type: application/json');
        echo json_encode(["status" => 422, "message" => "Gagal mendapatkan data tagihan"]);
        exit;
    }
}

function getUAkun(): void
{
    $dbData['host'] = $_ENV['DB_HOST'] ?? '127.0.0.1';
    $dbData['user'] = $_ENV['DB_USERNAME'] ?? 'root';
    $dbData['pass'] = $_ENV['DB_PASSWORD'] ?? '';
    $dbData['port'] = $_ENV['DB_PORT'] ?? '';
    $dbData['name'] = $_ENV['DB_DATABASE'] ?? 'test';

    $conn = new conn(); //connect to database
    $pdo = $conn->DBConnect($dbData);

    $data = $pdo->prepare("
            select KodeAkun, NamaAkun, NoRek from u_akun order by KodeAkun asc
        ");

    $data->execute();
    $data = $data->fetchAll(PDO::FETCH_ASSOC);

    http_response_code(200);
    header('Content-Type: application/json');
    echo json_encode(["status" => 200, "data" => $data]);
    exit;
}

/** Tagihan belum lunas + AA/nominal — untuk Manual Pembayaran PMB */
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

        $rules = [
            'nomor_pendaftaran' => 'required',
        ];
        $validator = Validator::make($arrayJwt, $rules);
        if ($validator->fails()) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => $validator->firstError()]);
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
            echo json_encode([
                "status" => 422,
                "message" => "Siswa dengan nomor pendaftaran " . $arrayJwt['nomor_pendaftaran'] . " tidak ditemukan"
            ]);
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
                GREATEST(scctbill.BILLAM - COALESCE(scctbill.BILLPAID, 0), 0) AS SisaTagihan,
                scctbill.PAIDST AS StatusBayar,
                scctbill.PAIDDT AS TanggalBayar,
                COALESCE(scctbill.isINSTALLABLE, 0) AS BisaCicil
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
        error_log(
            "[" . date('Y-m-d H:i:s') . "] getTagihanBelumLunas: " . $th->getMessage() . " in " . $th->getFile() . ":" . $th->getLine() . "\n",
            3,
            __DIR__ . "/error.log"
        );
        http_response_code(422);
        header('Content-Type: application/json');
        echo json_encode(["status" => 422, "message" => "Gagal mendapatkan tagihan belum lunas"]);
        exit;
    }
}

/**
 * Manual bayar teller (Cash / BMI / Transfer) — konsep sama SIKEU Manual Pembayaran.
 * Coba BuilderPaymentCash dulu; fallback update scctbill + insert sccttran.
 */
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

        $rules = [
            'nomor_pendaftaran' => 'required',
            'tanggal' => 'required',
            'bank' => 'required',
            'tagihan' => 'required|array|min:1',
        ];
        $validator = Validator::make($arrayJwt, $rules);
        if ($validator->fails()) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => $validator->firstError()]);
            exit;
        }

        $nodaft = $arrayJwt['nomor_pendaftaran'];
        $bank = (string) $arrayJwt['bank'];
        $tanggalDmy = $arrayJwt['tanggal'];
        $tagihanList = $arrayJwt['tagihan'];
        $userLabel = (string) ($arrayJwt['user'] ?? 'pmb');

        if (!in_array($bank, ['1140000', '1140001', '1140003'], true)) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => "Bank tidak valid (gunakan 1140000/1140001/1140003)"]);
            exit;
        }

        $dt = DateTime::createFromFormat('d-m-Y', $tanggalDmy);
        if (!$dt) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => "Format tanggal harus dd-mm-yyyy"]);
            exit;
        }
        $paidAt = $dt->format('Y-m-d') . ' ' . date('H:i:s');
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
            if ($aa === null || $aa === '' || $nominal <= 0) {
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
            $billStmt->bindValue(":aa", $aa);
            $billStmt->bindValue(":custid", $custId);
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
            // Jangan pakai PAYMENTLEFT mentah (sering 0 di insert lama)
            $sisa = max(0, $billAm - $billPaid);

            if ($nominal > $sisa) {
                $pdo->rollBack();
                http_response_code(422);
                header('Content-Type: application/json');
                echo json_encode(["status" => 422, "message" => "Nominal melebihi sisa tagihan {$bill['BILLNM']}"]);
                exit;
            }
            if ($nominal < $sisa && (string) ($bill['isINSTALLABLE'] ?? '') !== '1') {
                $pdo->rollBack();
                http_response_code(422);
                header('Content-Type: application/json');
                echo json_encode(["status" => 422, "message" => "Tagihan {$bill['BILLNM']} harus dibayar lunas"]);
                exit;
            }

            $builderOk = false;
            try {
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
                $res = trim((string) (($fx->fetch(PDO::FETCH_ASSOC)['builder_result'] ?? '')));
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
                        PAYMENTLEFT = :leftamt,
                        INSTALLMENT = :cicil,
                        PAIDST = :paidst,
                        PAIDDT = :paiddt,
                        FIDBANK = :fidbank,
                        NOREFF = 'MNL'
                    WHERE AA = :aa AND CUSTID = :custid
                ");
                $upd->execute([
                    ':paid' => $newPaid,
                    ':leftamt' => $newLeft,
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
        error_log(
            "[" . date('Y-m-d H:i:s') . "] manualBayar: " . $th->getMessage() . " in " . $th->getFile() . ":" . $th->getLine() . "\n",
            3,
            __DIR__ . "/error.log"
        );
        http_response_code(422);
        header('Content-Type: application/json');
        echo json_encode(["status" => 422, "message" => "Gagal proses ManualBayar: " . $th->getMessage()]);
        exit;
    }
}

/**
 * Hapus peserta double yang belum bayar.
 * Dipanggil admin PMB. Jika sudah ada pembayaran atau transaksi, ditolak.
 */
function deletePeserta(): void
{
    try {
        $input = file_get_contents("php://input");
        $arrToken = json_decode($input, true);
        $token = $arrToken["token"] ?? null;
        if (!$token) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => "Token tidak ditemukan"]);
            exit;
        }

        $jwt = new JWT();
        $key = $_ENV['JWT_KEY'] ?? '';
        $decodeJwt = $jwt->decode($token, new Key($key, 'HS256'));
        $arrayJwt = json_decode(json_encode($decodeJwt), true);

        $dbData['host'] = $_ENV['DB_HOST'] ?? '127.0.0.1';
        $dbData['user'] = $_ENV['DB_USERNAME'] ?? 'root';
        $dbData['pass'] = $_ENV['DB_PASSWORD'] ?? '';
        $dbData['port'] = $_ENV['DB_PORT'] ?? '';
        $dbData['name'] = $_ENV['DB_DATABASE'] ?? 'test';

        $conn = new conn();
        $pdo = $conn->DBConnect($dbData);

        $rules = [
            'nomor_pendaftaran' => 'required',
        ];
        $validator = Validator::make($arrayJwt, $rules);
        if ($validator->fails()) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => $validator->firstError()]);
            exit;
        }

        $no = trim((string) $arrayJwt['nomor_pendaftaran']);
        $siswa = $pdo->prepare("
            SELECT CUSTID, NUM2ND, NOCUST, NMCUST FROM scctcust
            WHERE NUM2ND = :nodaft OR NOCUST = :nodaft
            LIMIT 1
        ");
        $siswa->execute([':nodaft' => $no]);
        $cust = $siswa->fetch(PDO::FETCH_ASSOC);

        if (!$cust) {
            http_response_code(200);
            header('Content-Type: application/json');
            echo json_encode([
                "status" => 200,
                "message" => "Data tagihan tidak ditemukan, tidak perlu dihapus",
                "deleted" => false,
            ]);
            exit;
        }

        $custId = $cust['CUSTID'];

        $paidBill = $pdo->prepare("
            SELECT AA FROM scctbill
            WHERE CUSTID = :custid
              AND (COALESCE(PAIDST, 0) = 1 OR COALESCE(BILLPAID, 0) > 0)
            LIMIT 1
        ");
        $paidBill->execute([':custid' => $custId]);
        if ($paidBill->fetch(PDO::FETCH_ASSOC)) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode([
                "status" => 422,
                "message" => "Peserta sudah ada pembayaran. Data tidak bisa dihapus.",
            ]);
            exit;
        }

        $paidTran = $pdo->prepare("SELECT CUSTID FROM sccttran WHERE CUSTID = :custid LIMIT 1");
        $paidTran->execute([':custid' => $custId]);
        if ($paidTran->fetch(PDO::FETCH_ASSOC)) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode([
                "status" => 422,
                "message" => "Peserta sudah ada transaksi pembayaran. Data tidak bisa dihapus.",
            ]);
            exit;
        }

        $pdo->beginTransaction();
        $delDetail = $pdo->prepare("DELETE FROM scctbill_detail WHERE CUSTID = :custid");
        $delDetail->execute([':custid' => $custId]);
        $delBill = $pdo->prepare("DELETE FROM scctbill WHERE CUSTID = :custid");
        $delBill->execute([':custid' => $custId]);
        $delCust = $pdo->prepare("DELETE FROM scctcust WHERE CUSTID = :custid");
        $delCust->execute([':custid' => $custId]);
        $pdo->commit();

        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode([
            "status" => 200,
            "message" => "Data peserta dan tagihan berhasil dihapus",
            "deleted" => true,
            "nama" => $cust['NMCUST'] ?? null,
            "nomor_pendaftaran" => $no,
        ]);
        exit;
    } catch (\Throwable $th) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log(
            "[" . date('Y-m-d H:i:s') . "] deletePeserta: " . $th->getMessage() . " in " . $th->getFile() . ":" . $th->getLine() . "\n",
            3,
            __DIR__ . "/error.log"
        );
        http_response_code(422);
        header('Content-Type: application/json');
        echo json_encode(["status" => 422, "message" => "Gagal menghapus data peserta"]);
        exit;
    }
}

switch ($metode) {
    case 'CreateTagihan':
        if (!$token) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => 'Token tidak ditemukan']);
            exit;
        }
        createTagihan();
        break;
    case 'CreateTagihanBulk':
        if (!$token) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => 'Token tidak ditemukan']);
            exit;
        }
        createTagihanBulk();
        break;
    case 'CekTagihan':
        if (!$token) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => 'Token tidak ditemukan']);
            exit;
        }
        cekTagihan();
        break;
    case 'cekTagihanDibayar':
        if (!$token) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => 'Token tidak ditemukan']);
            exit;
        }
        cekPaid();
        break;
    case 'GetTagihanBelumLunas':
        if (!$token) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => 'Token tidak ditemukan']);
            exit;
        }
        getTagihanBelumLunas();
        break;
    case 'ManualBayar':
        if (!$token) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => 'Token tidak ditemukan']);
            exit;
        }
        manualBayar();
        break;
    case 'DeletePeserta':
        if (!$token) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => 'Token tidak ditemukan']);
            exit;
        }
        deletePeserta();
        break;
    case 'getUAkun':
        getUAkun();
        break;
    case 'GenerateNewKey':
        $key = bin2hex(random_bytes(32));
        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode(["status" => 200, "message" => $key]);
        exit;
    default:
        http_response_code(422);
        header('Content-Type: application/json');
        echo json_encode(["status" => 422, "message" => "Metode '$metode' tidak valid"]);
        exit;
}