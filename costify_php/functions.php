<?php
require_once __DIR__.'/config.php';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params(['httponly'=>true,'secure'=>!empty($_SERVER['HTTPS']),'samesite'=>'Lax']);
    session_start();
}
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function redirect(string $url): never { header('Location: '.$url); exit; }
function flash(string $message, string $type='success'): void { $_SESSION['flash']=['message'=>$message,'type'=>$type]; }
function take_flash(): ?array { $f=$_SESSION['flash']??null; unset($_SESSION['flash']); return $f; }
function csrf(): string { if(empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(32)); return $_SESSION['csrf']; }
function verify_csrf(): void {
    if ($_SERVER['REQUEST_METHOD']==='POST' && !hash_equals($_SESSION['csrf']??'', $_POST['_csrf']??'')) {
        http_response_code(419); exit('Token keamanan tidak valid. Muat ulang halaman.');
    }
}
function user(): ?array { return $_SESSION['user']??null; }
function require_login(): array { if(!user()) { flash('Silakan login terlebih dahulu.','error'); redirect('index.php?page=login'); } return user(); }
function require_role(string $role): array { $u=require_login(); if($u['role']!==$role){http_response_code(403);exit('Akses ditolak.');} return $u; }
function rupiah($n): string { return 'Rp '.number_format((float)$n,0,',','.'); }
function dt($s): string { return $s ? date('d-m-Y H:i',strtotime($s)) : '-'; }
function dmy($s): string { return $s ? date('d-m-Y',strtotime($s)) : '-'; }
function run_lazy_updates(): void {
    $pdo=db();
    $pdo->exec("UPDATE reservasi SET status_reservasi='KEDALUWARSA' WHERE status_reservasi='DISETUJUI' AND batas_pembayaran IS NOT NULL AND batas_pembayaran < UTC_TIMESTAMP()");
    $pdo->exec("UPDATE penyewaan p JOIN reservasi r ON r.id_reservasi=p.RESERVASI_id_reservasi JOIN kamar k ON k.id_kamar=r.KAMAR_id_kamar SET p.status_penyewaan='SELESAI', k.status_kamar='TERSEDIA' WHERE p.status_penyewaan='AKTIF' AND p.tanggal_berakhir < CURDATE()");
}
function upload_image(string $field, string $prefix): ?string {
    if(empty($_FILES[$field]['name'])) return null;
    $f=$_FILES[$field];
    if($f['error']!==UPLOAD_ERR_OK || $f['size']>2*1024*1024) throw new RuntimeException('File maksimal 2 MB.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext=['image/jpeg'=>'jpg','image/png'=>'png'][$mime]??null;
    if(!$ext) throw new RuntimeException('File harus JPG atau PNG.');
    $name=$prefix.'_'.bin2hex(random_bytes(12)).'.'.$ext;
    if(!move_uploaded_file($f['tmp_name'],__DIR__.'/uploads/'.$name)) throw new RuntimeException('Gagal menyimpan file.');
    return 'uploads/'.$name;
}
function room_color(array $r, ?array $u): string {
    if(($r['status_kamar']??null)==='DISEWA' && $u && !empty($r['my_active'])) return 'blue';
    if(($r['status_kamar']??null)==='PERBAIKAN' || $r['status_kamar']===null) return 'yellow';
    if($r['status_kamar']==='DISEWA') return 'red';
    return 'green';
}
function room_status_label(string $color): string { return ['blue'=>'Kamar Saya','green'=>'Tersedia','red'=>'Disewa','yellow'=>'Perbaikan'][$color]??'Tidak diketahui'; }
function next_trx(PDO $pdo): string {
    $n=(int)$pdo->query("SELECT COUNT(*) FROM pembayaran")->fetchColumn()+1;
    do { $code='TRX'.str_pad((string)$n,3,'0',STR_PAD_LEFT); $q=$pdo->prepare("SELECT COUNT(*) FROM pembayaran WHERE kode_transaksi=?"); $q->execute([$code]); if((int)$q->fetchColumn()===0) return $code; $n++; } while($n<100000);
    throw new RuntimeException('Tidak dapat membuat kode transaksi.');
}
function post_str(string $key): string { return trim((string)($_POST[$key]??'')); }
function save_report(PDO $pdo, int $uid, int $kid, string $title, string $desc, ?string $photo): void {
    $s=$pdo->prepare("INSERT INTO laporan(judul_laporan,deskripsi_laporan,foto_laporan,tanggal_laporan,status_laporan,USER_id_user,KAMAR_id_kamar) VALUES(?,?,?,UTC_TIMESTAMP(),'MENUNGGU',?,?)");
    $s->execute([$title,$desc,$photo,$uid,$kid]);
}
