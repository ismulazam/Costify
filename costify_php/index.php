<?php
require_once __DIR__.'/functions.php';
verify_csrf();
$pdo=db();
try { run_lazy_updates(); } catch(Throwable $e) { /* displayed pages remain usable if legacy data has edge cases */ }
$page=$_GET['page']??'home';
$u=user();

if($_SERVER['REQUEST_METHOD']==='POST') {
    $action=post_str('action');
    try {
        if($action==='register') {
            $name=post_str('nama_lengkap'); $email=strtolower(post_str('email')); $pass=(string)($_POST['password']??''); $confirm=(string)($_POST['konfirmasi']??''); $hp=post_str('no_hp');
            if($name==='' || !filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($pass)<8 || $pass!==$confirm) throw new RuntimeException('Periksa nama, email, password minimal 8 karakter, dan konfirmasi password.');
            $s=$pdo->prepare("INSERT INTO user(nama_lengkap,email,password,no_hp,role) VALUES(?,?,?,?, 'ANAK_KOS')");
            $s->execute([$name,$email,password_hash($pass,PASSWORD_DEFAULT),$hp?:null]);
            flash('Registrasi berhasil. Silakan login.'); redirect('index.php?page=login');
        }
        if($action==='login') {
            $s=$pdo->prepare("SELECT * FROM user WHERE email=?"); $s->execute([strtolower(post_str('email'))]); $found=$s->fetch(); $pass=(string)($_POST['password']??'');
            $valid=false;
            if($found) {
                if(str_starts_with($found['password'],'$2y$') || str_starts_with($found['password'],'$argon2')) $valid=password_verify($pass,$found['password']);
                else $valid=hash_equals((string)$found['password'],$pass); // compatibility for the supplied demo seed only
            }
            if(!$valid) throw new RuntimeException('Email atau password tidak valid.');
            session_regenerate_id(true); $_SESSION['user']=['id'=>(int)$found['id_user'],'name'=>$found['nama_lengkap'],'email'=>$found['email'],'role'=>$found['role']];
            redirect($found['role']==='IBU_KOS'?'index.php?page=admin':'index.php');
        }
        if($action==='logout') { $_SESSION=[]; session_regenerate_id(true); flash('Anda telah logout.'); redirect('index.php'); }

        $actor=require_login(); $uid=(int)$actor['id'];
        if($action==='reserve') {
            require_role('ANAK_KOS'); $kid=(int)($_POST['kamar_id']??0); $pdo->beginTransaction();
            $s=$pdo->prepare("SELECT * FROM kamar WHERE id_kamar=? FOR UPDATE"); $s->execute([$kid]); $room=$s->fetch();
            if(!$room || $room['status_kamar']!=='TERSEDIA') throw new RuntimeException('Kamar tidak tersedia untuk reservasi.');
            $s=$pdo->prepare("SELECT COUNT(*) FROM reservasi WHERE USER_id_user=? AND KAMAR_id_kamar=? AND status_reservasi IN ('MENUNGGU','DISETUJUI')"); $s->execute([$uid,$kid]);
            if((int)$s->fetchColumn()>0) throw new RuntimeException('Anda sudah memiliki reservasi aktif untuk kamar ini.');
            $s=$pdo->prepare("INSERT INTO reservasi(tanggal_reservasi,status_reservasi,USER_id_user,KAMAR_id_kamar) VALUES(UTC_TIMESTAMP(),'MENUNGGU',?,?)"); $s->execute([$uid,$kid]);
            $pdo->commit(); flash('Reservasi dikirim dan menunggu persetujuan Ibu Kos.'); redirect('index.php?page=room&id='.$kid);
        }
        if($action==='cancel_reservation') {
            require_role('ANAK_KOS'); $s=$pdo->prepare("UPDATE reservasi SET status_reservasi='DIBATALKAN' WHERE id_reservasi=? AND USER_id_user=? AND status_reservasi IN ('MENUNGGU','DISETUJUI')"); $s->execute([(int)$_POST['reservasi_id'],$uid]);
            flash($s->rowCount()?'Reservasi dibatalkan.':'Reservasi tidak dapat dibatalkan.'); redirect($_SERVER['HTTP_REFERER']??'index.php');
        }
        if($action==='approve' || $action==='reject') {
            require_role('IBU_KOS'); $rid=(int)$_POST['reservasi_id']; $pdo->beginTransaction();
            $s=$pdo->prepare("SELECT r.*,k.status_kamar FROM reservasi r JOIN kamar k ON k.id_kamar=r.KAMAR_id_kamar WHERE r.id_reservasi=? FOR UPDATE"); $s->execute([$rid]); $r=$s->fetch();
            if(!$r || $r['status_reservasi']!=='MENUNGGU') throw new RuntimeException('Reservasi tidak lagi menunggu.');
            if($action==='reject') $pdo->prepare("UPDATE reservasi SET status_reservasi='DITOLAK' WHERE id_reservasi=?")->execute([$rid]);
            else {
                if($r['status_kamar']!=='TERSEDIA') throw new RuntimeException('Kamar tidak tersedia.');
                $s=$pdo->prepare("SELECT COUNT(*) FROM reservasi WHERE KAMAR_id_kamar=? AND status_reservasi='DISETUJUI' AND batas_pembayaran>UTC_TIMESTAMP()"); $s->execute([$r['KAMAR_id_kamar']]);
                if((int)$s->fetchColumn()>0) throw new RuntimeException('Sudah ada reservasi disetujui yang masih berlaku.');
                $pdo->prepare("UPDATE reservasi SET status_reservasi='DISETUJUI',tanggal_persetujuan=UTC_TIMESTAMP(),batas_pembayaran=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 24 HOUR) WHERE id_reservasi=?")->execute([$rid]);
            }
            $pdo->commit(); flash($action==='approve'?'Reservasi disetujui.':'Reservasi ditolak.'); redirect('index.php?page=admin');
        }
        if($action==='payment') {
            require_role('ANAK_KOS'); $rid=(int)($_POST['reservasi_id']??0); $duration=(int)($_POST['durasi']??0); $method=(int)($_POST['metode']??0); $outcome=post_str('hasil');
            if($duration<1||$duration>3||!in_array($outcome,['BERHASIL','GAGAL','DIBATALKAN'],true)) throw new RuntimeException('Input pembayaran tidak valid.');
            $pdo->beginTransaction();
            $s=$pdo->prepare("SELECT r.*,k.* FROM reservasi r JOIN kamar k ON k.id_kamar=r.KAMAR_id_kamar WHERE r.id_reservasi=? AND r.USER_id_user=? FOR UPDATE"); $s->execute([$rid,$uid]); $r=$s->fetch();
            if(!$r || $r['status_reservasi']!=='DISETUJUI' || strtotime($r['batas_pembayaran'])<time()) throw new RuntimeException('Reservasi tidak dapat dibayar atau sudah kedaluwarsa.');
            $m=$pdo->prepare("SELECT * FROM metode_pembayaran WHERE id_metode=?"); $m->execute([$method]); if(!$m->fetch()) throw new RuntimeException('Metode pembayaran tidak valid.');
            $trx=next_trx($pdo); $amount=(float)$r['harga_sewa']*$duration;
            $s=$pdo->prepare("INSERT INTO pembayaran(jenis_pembayaran,kode_transaksi,jumlah_pembayaran,durasi_sewa,tanggal_transaksi,status_pembayaran,RESERVASI_id_reservasi,PENYEWAAN_id_penyewaan,METODE_PEMBAYARAN_id_metode) VALUES('AWAL',?,?,?,UTC_TIMESTAMP(),?,?,NULL,?)");
            $s->execute([$trx,$amount,$duration,$outcome,$rid,$method]);
            if($outcome==='BERHASIL') {
                if($r['status_kamar']!=='TERSEDIA') throw new RuntimeException('Kamar telah berubah status.');
                $pdo->prepare("UPDATE reservasi SET status_reservasi='DIKONFIRMASI' WHERE id_reservasi=?")->execute([$rid]);
                $pdo->prepare("INSERT INTO penyewaan(tanggal_mulai,tanggal_berakhir,durasi_sewa,status_penyewaan,RESERVASI_id_reservasi) VALUES(CURDATE(),DATE_ADD(CURDATE(),INTERVAL ? MONTH),?,'AKTIF',?)")->execute([$duration,$duration,$rid]);
                $pdo->prepare("UPDATE kamar SET status_kamar='DISEWA' WHERE id_kamar=?")->execute([$r['id_kamar']]);
                $pdo->prepare("UPDATE reservasi SET status_reservasi='DITOLAK' WHERE KAMAR_id_kamar=? AND id_reservasi<>? AND status_reservasi='MENUNGGU'")->execute([$r['id_kamar'],$rid]);
            }
            $pdo->commit(); flash('Transaksi '.$trx.' tercatat dengan status '.$outcome.'.'); redirect('index.php?page=room&id='.$r['id_kamar']);
        }
        if($action==='extend') {
            require_role('ANAK_KOS'); $lease=(int)$_POST['lease_id']; $duration=(int)$_POST['durasi']; $method=(int)$_POST['metode']; $outcome=post_str('hasil');
            if($duration<1||$duration>3||!in_array($outcome,['BERHASIL','GAGAL','DIBATALKAN'],true)) throw new RuntimeException('Input tidak valid.');
            $pdo->beginTransaction();
            $s=$pdo->prepare("SELECT p.*,r.KAMAR_id_kamar,k.harga_sewa FROM penyewaan p JOIN reservasi r ON r.id_reservasi=p.RESERVASI_id_reservasi JOIN kamar k ON k.id_kamar=r.KAMAR_id_kamar WHERE p.id_penyewaan=? AND r.USER_id_user=? AND p.status_penyewaan='AKTIF' FOR UPDATE"); $s->execute([$lease,$uid]); $l=$s->fetch();
            if(!$l) throw new RuntimeException('Penyewaan tidak ditemukan.');
            $s=$pdo->prepare("SELECT COUNT(*) FROM metode_pembayaran WHERE id_metode=?"); $s->execute([$method]); if(!(int)$s->fetchColumn()) throw new RuntimeException('Metode tidak valid.');
            $trx=next_trx($pdo); $amount=(float)$l['harga_sewa']*$duration;
            $s=$pdo->prepare("INSERT INTO pembayaran(jenis_pembayaran,kode_transaksi,jumlah_pembayaran,durasi_sewa,tanggal_transaksi,status_pembayaran,RESERVASI_id_reservasi,PENYEWAAN_id_penyewaan,METODE_PEMBAYARAN_id_metode) VALUES('PERPANJANGAN',?,?,?,UTC_TIMESTAMP(),?,NULL,?,?)");
            $s->execute([$trx,$amount,$duration,$outcome,$lease,$method]);
            if($outcome==='BERHASIL') $pdo->prepare("UPDATE penyewaan SET tanggal_berakhir=DATE_ADD(tanggal_berakhir,INTERVAL ? MONTH),durasi_sewa=durasi_sewa+? WHERE id_penyewaan=?")->execute([$duration,$duration,$lease]);
            $pdo->commit(); flash('Transaksi '.$trx.' tercatat dengan status '.$outcome.'.'); redirect('index.php?page=myroom&id='.$l['KAMAR_id_kamar']);
        }
        if($action==='report' || $action==='end_lease') {
            require_role('ANAK_KOS'); $lease=(int)($_POST['lease_id']??0); $title=post_str('judul'); $desc=post_str('deskripsi');
            if($title===''||$desc==='') throw new RuntimeException('Judul dan deskripsi laporan wajib diisi.');
            $pdo->beginTransaction();
            $s=$pdo->prepare("SELECT p.*,r.KAMAR_id_kamar FROM penyewaan p JOIN reservasi r ON r.id_reservasi=p.RESERVASI_id_reservasi WHERE p.id_penyewaan=? AND r.USER_id_user=? AND p.status_penyewaan='AKTIF' FOR UPDATE"); $s->execute([$lease,$uid]); $l=$s->fetch();
            if(!$l) throw new RuntimeException('Penyewaan aktif tidak ditemukan.');
            $photo=upload_image('foto','laporan'); save_report($pdo,$uid,(int)$l['KAMAR_id_kamar'],$title,$desc,$photo);
            if($action==='end_lease') {
                $pdo->prepare("UPDATE penyewaan SET status_penyewaan='DIBATALKAN' WHERE id_penyewaan=?")->execute([$lease]);
                $pdo->prepare("UPDATE kamar SET status_kamar='TERSEDIA' WHERE id_kamar=?")->execute([$l['KAMAR_id_kamar']]);
            }
            $pdo->commit(); flash($action==='end_lease'?'Kontrak diakhiri dan laporan dikirim.':'Laporan berhasil dikirim.'); redirect('index.php?page=myroom&id='.$l['KAMAR_id_kamar']);
        }
        if($action==='add_room') {
            require_role('IBU_KOS'); $no=post_str('nomor_kamar'); $type=post_str('tipe_kamar'); $price=(float)($_POST['harga_sewa']??0);
            if($no===''||$type===''||$price<=0) throw new RuntimeException('Nomor, tipe, dan harga kamar wajib diisi dengan benar.');
            $photo=upload_image('foto','kamar');
            $s=$pdo->prepare("INSERT INTO kamar(nomor_kamar,tipe_kamar,harga_sewa,fasilitas,deskripsi,foto_kamar,status_kamar) VALUES(?,?,?,?,?,?,'TERSEDIA')");
            $s->execute([$no,$type,$price,post_str('fasilitas'),post_str('deskripsi'),$photo]); flash('Kamar berhasil ditambahkan.'); redirect('index.php?page=admin');
        }
        if($action==='room_status') {
            require_role('IBU_KOS'); $kid=(int)$_POST['kamar_id']; $status=post_str('status');
            if(!in_array($status,['TERSEDIA','PERBAIKAN'],true)) throw new RuntimeException('Status tidak valid.');
            $s=$pdo->prepare("SELECT status_kamar FROM kamar WHERE id_kamar=? FOR UPDATE"); $s->execute([$kid]); $r=$s->fetch();
            if(!$r||$r['status_kamar']==='DISEWA') throw new RuntimeException('Kamar yang sedang disewa tidak dapat diubah.');
            $s=$pdo->prepare("SELECT COUNT(*) FROM reservasi WHERE KAMAR_id_kamar=? AND status_reservasi='DISETUJUI' AND batas_pembayaran>UTC_TIMESTAMP()"); $s->execute([$kid]);
            if($status==='PERBAIKAN' && (int)$s->fetchColumn()>0) throw new RuntimeException('Masih ada reservasi disetujui yang berlaku.');
            $pdo->prepare("UPDATE kamar SET status_kamar=? WHERE id_kamar=?")->execute([$status,$kid]); flash('Status kamar diperbarui.'); redirect('index.php?page=admin');
        }
        if($action==='report_status') {
            require_role('IBU_KOS'); $id=(int)$_POST['laporan_id']; $status=post_str('status'); $note=post_str('catatan');
            if($status==='DIPROSES') $s=$pdo->prepare("UPDATE laporan SET status_laporan='DIPROSES' WHERE id_laporan=? AND status_laporan='MENUNGGU'");
            elseif($status==='SELESAI' && $note!=='') { $s=$pdo->prepare("UPDATE laporan SET status_laporan='SELESAI',catatan_penyelesaian=? WHERE id_laporan=? AND status_laporan IN ('MENUNGGU','DIPROSES')"); $s->execute([$note,$id]); flash($s->rowCount()?'Laporan diselesaikan.':'Status laporan tidak berubah.'); redirect('index.php?page=reports'); }
            else throw new RuntimeException('Catatan penyelesaian wajib diisi.');
            $s->execute([$id]); flash('Status laporan diperbarui.'); redirect('index.php?page=reports');
        }
        throw new RuntimeException('Aksi tidak dikenal.');
    } catch(Throwable $ex) {
        if($pdo->inTransaction()) $pdo->rollBack();
        flash($ex instanceof PDOException ? (str_contains($ex->getMessage(),'Duplicate')?'Data duplikat. Periksa kembali input.':'Terjadi kesalahan database.') : $ex->getMessage(),'error');
        redirect($_SERVER['HTTP_REFERER']??'index.php');
    }
}

if($u && $u['role']==='IBU_KOS' && !in_array($page,['admin','reports','addroom','logout'],true)) redirect('index.php?page=admin');
if(in_array($page,['admin','reports','addroom'],true)) require_role('IBU_KOS');
if(in_array($page,['myroom','pay'],true)) require_role('ANAK_KOS');

function csrf_input(): void { echo '<input type="hidden" name="_csrf" value="'.e(csrf()).'">'; }

function header_ui(string $title, string $page = 'home'): void {
    $u = user();
    $f = take_flash();
    echo '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>'.e($title).' · Costify</title>';
    echo '<link rel="stylesheet" href="assets/style.css">';
    echo '<script src="https://unpkg.com/lucide@latest"></script>';
    echo '</head><body>';

    echo '<div class="top-nav-wrapper"><header class="top">';
    echo '<a class="brand" href="index.php"><span class="brand-icon"><i data-lucide="building-2" style="width:18px;height:18px"></i></span><span>Costify<span class="brand-dot">.</span></span></a>';

    echo '<nav class="glass-nav" aria-label="Navigasi Utama">';
    if ($u) {
        if ($u['role'] === 'ANAK_KOS') {
            echo '<a href="index.php" class="'.($page==='home'?'active':'').'"><i data-lucide="layout-grid" style="width:15px;height:15px"></i>Lobby</a>';
            echo '<a href="index.php#daftar-kamar" class="'.($page==='room'?'active':'').'"><i data-lucide="bed-double" style="width:15px;height:15px"></i>Kamar</a>';
            if ($page === 'myroom') {
                echo '<a href="#" class="active"><i data-lucide="key-round" style="width:15px;height:15px"></i>Kamar Saya</a>';
            }
        } elseif ($u['role'] === 'IBU_KOS') {
            echo '<a href="index.php?page=admin" class="'.($page==='admin'?'active':'').'"><i data-lucide="layout-dashboard" style="width:15px;height:15px"></i>Dashboard</a>';
            echo '<a href="index.php?page=reports" class="'.($page==='reports'?'active':'').'"><i data-lucide="message-square-warning" style="width:15px;height:15px"></i>Laporan</a>';
            echo '<a href="index.php?page=addroom" class="'.($page==='addroom'?'active':'').'"><i data-lucide="plus-circle" style="width:15px;height:15px"></i>Tambah Kamar</a>';
        }
    } else {
        echo '<a href="index.php" class="'.($page==='home'?'active':'').'"><i data-lucide="home" style="width:15px;height:15px"></i>Lobby</a>';
        echo '<a href="index.php#daftar-kamar"><i data-lucide="bed-double" style="width:15px;height:15px"></i>Daftar Kamar</a>';
        echo '<a href="index.php?page=login" class="'.($page==='login'?'active':'').'"><i data-lucide="log-in" style="width:15px;height:15px"></i>Login</a>';
    }
    echo '</nav>';

    echo '<div class="top-actions">';
    if ($u) {
        $initial = strtoupper(substr(trim($u['name']), 0, 1));
        echo '<div class="user-pill"><span class="user-avatar-sm">'.e($initial).'</span><span>'.e($u['name']).'</span></div>';
        echo '<form method="post" class="inline">';
        csrf_input();
        echo '<input type="hidden" name="action" value="logout">';
        echo '<button class="nav-cta-lime" type="submit"><i data-lucide="log-out" style="width:15px;height:15px"></i>Logout</button>';
        echo '</form>';
    } else {
        echo '<a class="nav-cta-glass" href="index.php?page=login">Masuk</a>';
        echo '<a class="nav-cta-lime" href="index.php?page=register">Daftar Sekarang</a>';
    }
    echo '</div>';
    echo '</header></div>';

    echo '<main class="page-shell">';
    if ($f) {
        $icon = $f['type']==='error' ? 'alert-circle' : ($f['type']==='info' ? 'info' : 'check-circle-2');
        echo '<div class="alert '.e($f['type']).'"><i data-lucide="'.$icon.'" style="width:18px;height:18px;flex-shrink:0"></i><span>'.e($f['message']).'</span></div>';
    }
}

function app_sidebar(string $page, ?array $u, int $pendingReports = 0, ?int $myActiveRoomId = null): void {
    echo '<aside class="app-sidebar"><div>';
    echo '<div class="sidebar-group"><div class="sidebar-label">GENERAL</div><nav class="sidebar-menu">';
    if ($u && $u['role'] === 'IBU_KOS') {
        echo '<a class="sidebar-item '.($page==='admin'?'active':'').'" href="index.php?page=admin"><i data-lucide="layout-dashboard" style="width:17px;height:17px"></i><span>Dashboard</span></a>';
        echo '<a class="sidebar-item '.($page==='reports'?'active':'').'" href="index.php?page=reports"><i data-lucide="clipboard-list" style="width:17px;height:17px"></i><span>Laporan Penghuni</span>';
        if ($pendingReports > 0) echo '<span class="badge-count">'.$pendingReports.'</span>';
        echo '</a>';
    } else {
        echo '<a class="sidebar-item '.($page==='home'?'active':'').'" href="index.php"><i data-lucide="layout-grid" style="width:17px;height:17px"></i><span>Lobby Kamar</span></a>';
        if ($myActiveRoomId) {
            echo '<a class="sidebar-item '.($page==='myroom'?'active':'').'" href="index.php?page=myroom&id='.$myActiveRoomId.'"><i data-lucide="key-round" style="width:17px;height:17px"></i><span>Kamar Saya</span></a>';
        }
    }
    echo '</nav></div>';

    echo '<div class="sidebar-group"><div class="sidebar-label">'.($u && $u['role']==='IBU_KOS' ? 'MANAGEMENT' : 'PERSONAL').'</div><nav class="sidebar-menu">';
    if ($u && $u['role'] === 'IBU_KOS') {
        echo '<a class="sidebar-item '.($page==='addroom'?'active':'').'" href="index.php?page=addroom"><i data-lucide="plus-square" style="width:17px;height:17px"></i><span>Tambah Kamar</span></a>';
    } elseif ($u && $u['role'] === 'ANAK_KOS') {
        echo '<a class="sidebar-item '.($page==='room'?'active':'').'" href="index.php#daftar-kamar"><i data-lucide="search" style="width:17px;height:17px"></i><span>Cari Kamar</span></a>';
        if ($page === 'pay') {
            echo '<a class="sidebar-item active" href="#"><i data-lucide="credit-card" style="width:17px;height:17px"></i><span>Pembayaran</span></a>';
        }
    } else {
        echo '<a class="sidebar-item '.($page==='login'?'active':'').'" href="index.php?page=login"><i data-lucide="log-in" style="width:17px;height:17px"></i><span>Masuk Akun</span></a>';
        echo '<a class="sidebar-item '.($page==='register'?'active':'').'" href="index.php?page=register"><i data-lucide="user-plus" style="width:17px;height:17px"></i><span>Daftar Anak Kos</span></a>';
    }
    echo '</nav></div>';
    echo '</div>';

    echo '<div class="sidebar-promo">';
    echo '<h4>Costify Smart Kos</h4>';
    echo '<p>Pantau ketersediaan kamar, reservasi online, dan laporan fasilitas dalam satu tempat.</p>';
    echo '</div></aside>';
}

function footer_ui(): void {
    echo '</main>';
    echo '<footer>© '.date('Y').' Costify · Sistem Manajemen Penyewaan Kos Modern</footer>';
    echo '<script>
    if (window.lucide) { lucide.createIcons(); }
    (function() {
        const navWrapper = document.querySelector(".top-nav-wrapper");
        if (!navWrapper) return;
        function syncNavScroll() {
            if (window.scrollY > 24) navWrapper.classList.add("scrolled");
            else navWrapper.classList.remove("scrolled");
        }
        window.addEventListener("scroll", syncNavScroll, { passive: true });
        syncNavScroll();
    })();
    (function() {
        const searchInput = document.getElementById("dashSearchInput");
        const statusFilter = document.getElementById("dashStatusFilter");
        function applyFilter() {
            const q = (searchInput ? searchInput.value : "").toLowerCase().trim();
            const st = (statusFilter ? statusFilter.value : "").toLowerCase().trim();
            document.querySelectorAll("[data-filter-item]").forEach(function(el) {
                const text = (el.getAttribute("data-search") || el.textContent || "").toLowerCase();
                const itemStatus = (el.getAttribute("data-status") || "").toLowerCase();
                const matchText = !q || text.indexOf(q) !== -1;
                const matchStatus = !st || itemStatus === st;
                el.style.display = (matchText && matchStatus) ? "" : "none";
            });
        }
        if (searchInput) searchInput.addEventListener("input", applyFilter);
        if (statusFilter) statusFilter.addEventListener("change", applyFilter);

        const exportBtn = document.getElementById("dashExportBtn");
        if (exportBtn) {
            exportBtn.addEventListener("click", function() {
                const table = document.querySelector(".app-main table");
                if (!table) { window.print(); return; }
                let csv = [];
                table.querySelectorAll("tr").forEach(function(row) {
                    if (row.style.display === "none") return;
                    let cols = [];
                    row.querySelectorAll("th, td").forEach(function(col) {
                        cols.push(\'"\' + col.innerText.replace(/\\s+/g, " ").trim().replace(/"/g, \'""\') + \'"\');
                    });
                    csv.push(cols.join(","));
                });
                const blob = new Blob([csv.join("\\n")], { type: "text/csv;charset=utf-8;" });
                const url = URL.createObjectURL(blob);
                const a = document.createElement("a");
                a.href = url;
                a.download = "costify-export.csv";
                a.click();
                URL.revokeObjectURL(url);
            });
        }
    })();
    </script>';
    echo '</body></html>';
}

function room_card(array $r, ?array $u): void {
    $color=room_color($r,$u);
    $label=room_status_label($color);
    $searchAttr = strtolower($r['nomor_kamar'].' '.$r['tipe_kamar'].' '.$label.' '.($r['fasilitas']??''));
    echo '<article class="room '.$color.'" data-filter-item data-status="'.e($color).'" data-search="'.e($searchAttr).'">';
    echo '<div class="roomtop"><span class="status-chip"><span class="dot"></span><span>'.e($label).'</span></span></div>';
    echo '<h3>'.e($r['nomor_kamar']).'</h3><p>'.e($r['tipe_kamar']).'</p>';
    echo '<strong>'.rupiah($r['harga_sewa']).' <small>/ bulan</small></strong>';
    echo '<div class="actions"><a class="btn ghost small" href="index.php?page=room&id='.(int)$r['id_kamar'].'">Observasi</a>';
    if($color==='blue') echo '<a class="btn lime small" href="index.php?page=myroom&id='.(int)$r['id_kamar'].'">Kamar Saya</a>';
    echo '</div></article>';
}

$myActiveRoomId = null;
if ($u && $u['role'] === 'ANAK_KOS') {
    $qMy = $pdo->prepare("SELECT r.KAMAR_id_kamar FROM penyewaan p JOIN reservasi r ON r.id_reservasi=p.RESERVASI_id_reservasi WHERE r.USER_id_user=? AND p.status_penyewaan='AKTIF' LIMIT 1");
    $qMy->execute([$u['id']]);
    $foundRoom = $qMy->fetchColumn();
    if ($foundRoom) $myActiveRoomId = (int)$foundRoom;
}
$pendingGlobal = 0;
if ($u && $u['role'] === 'IBU_KOS') {
    $pendingGlobal = (int)$pdo->query("SELECT COUNT(*) FROM laporan WHERE status_laporan='MENUNGGU'")->fetchColumn();
}

header_ui(ucfirst($page), $page);

if($page==='home') {
    $sql="SELECT k.*, EXISTS(SELECT 1 FROM penyewaan p JOIN reservasi r ON r.id_reservasi=p.RESERVASI_id_reservasi WHERE r.KAMAR_id_kamar=k.id_kamar AND r.USER_id_user=? AND p.status_penyewaan='AKTIF') my_active FROM kamar k ORDER BY nomor_kamar";
    $s=$pdo->prepare($sql); $s->execute([$u['id']??0]); $rooms=$s->fetchAll();

    $totalRooms = count($rooms);
    $availCount = 0; $rentedCount = 0; $maintCount = 0;
    foreach ($rooms as $rm) {
        $c = room_color($rm, $u);
        if ($c === 'green') $availCount++;
        elseif ($c === 'red' || $c === 'blue') $rentedCount++;
        else $maintCount++;
    }
    $availPct = $totalRooms > 0 ? round(($availCount / $totalRooms) * 100) : 0;
    $rentPct = $totalRooms > 0 ? round(($rentedCount / $totalRooms) * 100) : 0;
    $maintPct = $totalRooms > 0 ? round(($maintCount / $totalRooms) * 100) : 0;

    echo '<section class="hero-banner">';
    echo '<div class="hero-badge"><i data-lucide="sparkles" style="width:14px;height:14px"></i>SINGLE BUILDING · ROOM MANAGEMENT</div>';
    echo '<h1 class="hero-title">Temukan <span class="hero-highlight">Ruang Tinggal</span> yang Tepat &amp; Nyaman.</h1>';
    echo '<p class="hero-subtitle">Pantau ketersediaan kamar secara real-time, bandingkan fasilitas, dan ajukan reservasi kos secara online dengan mudah.</p>';
    echo '<div class="hero-cta-group">';
    echo '<a href="#daftar-kamar" class="btn-hero-primary"><i data-lucide="compass" style="width:17px;height:17px"></i>Jelajahi Kamar</a>';
    if ($u && $myActiveRoomId) {
        echo '<a href="index.php?page=myroom&id='.$myActiveRoomId.'" class="btn-hero-glass"><i data-lucide="key-round" style="width:17px;height:17px"></i>Kelola Kamar Saya</a>';
    } elseif (!$u) {
        echo '<a href="index.php?page=login" class="btn-hero-glass"><i data-lucide="log-in" style="width:17px;height:17px"></i>Masuk ke Akun</a>';
    }
    echo '</div></section>';

    echo '<div class="app-window" id="daftar-kamar">';
    app_sidebar($page, $u, $pendingGlobal, $myActiveRoomId);
    echo '<div class="app-main">';

    echo '<div class="dash-topbar"><div class="dash-greeting"><h2>'.($u ? 'Halo, '.e($u['name']) : 'Lobby Ketersediaan Kamar').'</h2><p>Ringkasan unit kos dan status hunian terkini</p></div>';
    echo '<div class="dash-controls"><div class="search-pill"><i data-lucide="search"></i><input id="dashSearchInput" type="search" placeholder="Cari nomor atau tipe kamar..."></div>';
    echo '<select id="dashStatusFilter" class="filter-select-pill"><option value="">Semua Status</option><option value="green">Tersedia</option><option value="red">Disewa</option><option value="yellow">Perbaikan</option>'.($u?'<option value="blue">Kamar Saya</option>':'').'</select></div></div>';

    echo '<div class="kpi-grid">';
    echo '<div class="kpi-card"><div class="kpi-head"><span class="kpi-title">Total Kamar</span><span class="kpi-pill info">100%</span></div><div class="kpi-value">'.$totalRooms.'</div><div class="kpi-foot"><span class="kpi-compare">Kapasitas gedung</span><a class="kpi-details" href="#grid-kamar">Details →</a></div></div>';
    echo '<div class="kpi-card"><div class="kpi-head"><span class="kpi-title">Kamar Tersedia</span><span class="kpi-pill up">'.$availPct.'%</span></div><div class="kpi-value">'.$availCount.'</div><div class="kpi-foot"><span class="kpi-compare">Siap direservasi</span><a class="kpi-details" href="#grid-kamar">Details →</a></div></div>';
    echo '<div class="kpi-card"><div class="kpi-head"><span class="kpi-title">Sedang Disewa</span><span class="kpi-pill lime">'.$rentPct.'%</span></div><div class="kpi-value">'.$rentedCount.'</div><div class="kpi-foot"><span class="kpi-compare">Hunian aktif</span><a class="kpi-details" href="#grid-kamar">Details →</a></div></div>';
    echo '<div class="kpi-card"><div class="kpi-head"><span class="kpi-title">Perbaikan</span><span class="kpi-pill warn">'.$maintPct.'%</span></div><div class="kpi-value">'.$maintCount.'</div><div class="kpi-foot"><span class="kpi-compare">Maintenance unit</span><a class="kpi-details" href="#grid-kamar">Details →</a></div></div>';
    echo '</div>';

    echo '<div class="chart-card"><div class="chart-header"><h3>Distribusi Status Kamar</h3><span>'.$totalRooms.' Total Unit</span></div><div class="bar-list">';
    echo '<div><div class="bar-item-head"><span>Tersedia untuk Reservasi</span><small>'.$availCount.' / '.$totalRooms.' kamar ('.$availPct.'%)</small></div><div class="bar-track"><div class="bar-fill" style="width:'.$availPct.'%"></div></div></div>';
    echo '<div><div class="bar-item-head"><span>Sedang Disewa</span><small>'.$rentedCount.' / '.$totalRooms.' kamar ('.$rentPct.'%)</small></div><div class="bar-track"><div class="bar-fill" style="width:'.$rentPct.'%"></div></div></div>';
    echo '<div><div class="bar-item-head"><span>Dalam Perbaikan</span><small>'.$maintCount.' / '.$totalRooms.' kamar ('.$maintPct.'%)</small></div><div class="bar-track"><div class="bar-fill" style="width:'.$maintPct.'%"></div></div></div>';
    echo '</div></div>';

    echo '<div class="sectionhead" id="grid-kamar"><h2>Daftar Kamar</h2><span class="pill">'.count($rooms).' kamar</span></div>';
    echo '<div class="legend"><span class="green">Tersedia</span><span class="red">Disewa</span><span class="yellow">Perbaikan</span>'.($u?'<span class="blue">Kamar Saya</span>':'').'</div>';
    echo '<div class="grid">';
    foreach($rooms as $r) room_card($r,$u);
    echo '</div>';
    echo '</div></div>';

} elseif($page==='login') {
    echo '<section class="hero-banner compact"><h1 class="hero-title">Masuk ke <span class="hero-highlight">Costify.</span></h1><p class="hero-subtitle">Akses dashboard kamar, reservasi, dan pembayaran Anda.</p></section>';
    echo '<section class="auth"><h1>Login</h1><p>Masuk ke akun Costify.</p><form method="post">'; csrf_input(); echo '<input type="hidden" name="action" value="login"><label>Email</label><input type="email" name="email" placeholder="nama@email.com" required><label>Password</label><input type="password" name="password" placeholder="Masukkan password" required><button class="btn lime full">Login</button></form><p style="margin-top:16px;text-align:center;font-size:13.5px">Belum punya akun? <a href="index.php?page=register"><b>Daftar sekarang</b></a></p></section>';

} elseif($page==='register') {
    echo '<section class="hero-banner compact"><h1 class="hero-title">Buat Akun <span class="hero-highlight">Anak Kos</span></h1><p class="hero-subtitle">Daftar gratis untuk mulai memesan kamar secara online.</p></section>';
    echo '<section class="auth"><h1>Buat Akun</h1><p>Lengkapi data diri Anda di bawah ini.</p><form method="post">'; csrf_input(); echo '<input type="hidden" name="action" value="register"><label>Nama lengkap</label><input name="nama_lengkap" required><label>Email</label><input type="email" name="email" required><label>Nomor HP (opsional)</label><input name="no_hp"><label>Password</label><input type="password" name="password" minlength="8" required><label>Konfirmasi password</label><input type="password" name="konfirmasi" minlength="8" required><button class="btn lime full">Daftar sebagai Anak Kos</button></form><p style="margin-top:16px;text-align:center;font-size:13.5px">Sudah punya akun? <a href="index.php?page=login"><b>Login</b></a></p></section>';

} elseif($page==='room') {
    $id=(int)($_GET['id']??0); $s=$pdo->prepare("SELECT k.*,EXISTS(SELECT 1 FROM penyewaan p JOIN reservasi r ON r.id_reservasi=p.RESERVASI_id_reservasi WHERE r.KAMAR_id_kamar=k.id_kamar AND r.USER_id_user=? AND p.status_penyewaan='AKTIF') my_active FROM kamar k WHERE id_kamar=?"); $s->execute([$u['id']??0,$id]); $r=$s->fetch();
    echo '<section class="hero-banner compact"><h1 class="hero-title">Detail <span class="hero-highlight">Kamar</span></h1><p class="hero-subtitle">Informasi lengkap fasilitas, harga sewa, dan status ketersediaan.</p></section>';
    echo '<div class="app-window">';
    app_sidebar($page, $u, $pendingGlobal, $myActiveRoomId);
    echo '<div class="app-main">';
    if(!$r){http_response_code(404);echo '<div class="panel"><h2>Kamar tidak ditemukan.</h2><a class="btn ghost" href="index.php">Kembali ke Lobby</a></div>';} else {
        echo '<a class="back-link" href="index.php"><i data-lucide="arrow-left" style="width:16px;height:16px"></i>Kembali ke lobby</a><section class="detail">';
        if($r['foto_kamar']) echo '<img class="roomphoto" src="'.e($r['foto_kamar']).'" alt="Foto kamar">';
        else echo '<div class="roomphoto" style="background:var(--surface-muted);display:flex;align-items:center;justify-content:center;color:var(--text-muted)"><i data-lucide="image" style="width:48px;height:48px"></i></div>';
        echo '<div><p class="eyebrow">DETAIL KAMAR</p><h1 style="margin:0 0 4px;font-size:32px;font-weight:800">'.e($r['nomor_kamar']).'</h1><h3 style="margin:0 0 10px;color:var(--text-secondary);font-weight:600">'.e($r['tipe_kamar']).'</h3><h2 style="margin:0 0 16px;color:var(--royal-blue);font-size:24px;font-weight:800">'.rupiah($r['harga_sewa']).' <small style="font-size:13px;color:var(--text-secondary);font-weight:500">/ bulan</small></h2><p>'.nl2br(e($r['deskripsi'])).'</p><p><b>Fasilitas:</b><br>'.nl2br(e($r['fasilitas'])).'</p><p>Status: <span class="pill '.($r['status_kamar']==='TERSEDIA'?'green':($r['status_kamar']==='DISEWA'?'red':'yellow')).'">'.e($r['status_kamar']??'PERBAIKAN').'</span></p>';
        if($u && $u['role']==='ANAK_KOS') {
            $s=$pdo->prepare("SELECT * FROM reservasi WHERE USER_id_user=? AND KAMAR_id_kamar=? AND status_reservasi IN ('MENUNGGU','DISETUJUI') ORDER BY tanggal_reservasi DESC LIMIT 1"); $s->execute([$u['id'],$id]); $my=$s->fetch();
            if($my){echo '<div class="alert info"><i data-lucide="clock" style="width:17px;height:17px"></i><span>Reservasi Anda: '.e($my['status_reservasi']).($my['status_reservasi']==='DISETUJUI'?' · Batas bayar '.dt($my['batas_pembayaran']):'').'</span></div><div class="actions">';
                if($my['status_reservasi']==='DISETUJUI') echo '<a class="btn lime" href="index.php?page=pay&id='.(int)$my['id_reservasi'].'">Bayar Reservasi</a>';
                echo '<form method="post" class="inline">'; csrf_input(); echo '<input type="hidden" name="action" value="cancel_reservation"><input type="hidden" name="reservasi_id" value="'.(int)$my['id_reservasi'].'"><button class="btn danger">Batalkan</button></form></div>';
            } elseif($r['status_kamar']==='TERSEDIA') {echo '<form method="post">';csrf_input();echo '<input type="hidden" name="action" value="reserve"><input type="hidden" name="kamar_id" value="'.$id.'"><button class="btn lime">Reservasi Kamar</button></form>';}
            else echo '<button class="btn disabled" disabled>Kamar tidak tersedia untuk reservasi</button>';
        } elseif(!$u) echo '<a class="btn lime" href="index.php?page=login">Login untuk reservasi</a>';
        echo '</div></section>';
    }
    echo '</div></div>';

} elseif($page==='pay') {
    $rid=(int)($_GET['id']??0); $s=$pdo->prepare("SELECT r.*,k.nomor_kamar,k.harga_sewa FROM reservasi r JOIN kamar k ON k.id_kamar=r.KAMAR_id_kamar WHERE r.id_reservasi=? AND r.USER_id_user=? AND r.status_reservasi='DISETUJUI'"); $s->execute([$rid,$u['id']]); $r=$s->fetch();
    echo '<section class="hero-banner compact"><h1 class="hero-title">Pembayaran <span class="hero-highlight">Reservasi</span></h1><p class="hero-subtitle">Selesaikan transaksi sebelum batas waktu berakhir.</p></section>';
    if(!$r || strtotime($r['batas_pembayaran'])<time()) echo '<section class="auth"><h2>Reservasi tidak dapat dibayar.</h2><a class="btn ghost" href="index.php">Kembali</a></section>';
    else { $methods=$pdo->query("SELECT * FROM metode_pembayaran")->fetchAll(); echo '<section class="auth wide"><h1>Pembayaran kamar '.e($r['nomor_kamar']).'</h1><p>Batas pembayaran: <b>'.dt($r['batas_pembayaran']).'</b> · Tarif: <b>'.rupiah($r['harga_sewa']).'/bulan</b></p><form method="post">';csrf_input();echo '<input type="hidden" name="action" value="payment"><input type="hidden" name="reservasi_id" value="'.$rid.'"><label>Durasi sewa</label><select name="durasi"><option value="1">1 bulan</option><option value="2">2 bulan</option><option value="3">3 bulan</option></select><label>Metode pembayaran</label><select name="metode">';
        foreach($methods as $m) echo '<option value="'.$m['id_metode'].'">'.e($m['jenis_metode'].' · '.$m['lokasi_pembayaran'].' · '.$m['nama_pemilik']).'</option>';
        echo '</select><p class="muted" style="margin-top:12px">Pembayaran prototype: pilih hasil simulasi.</p><div class="actions"><button class="btn lime" name="hasil" value="BERHASIL">Simulasikan Berhasil</button><button class="btn danger" name="hasil" value="GAGAL">Gagal</button><button class="btn ghost" name="hasil" value="DIBATALKAN">Batalkan</button></div></form></section>'; }

} elseif($page==='myroom') {
    $id=(int)($_GET['id']??0); $s=$pdo->prepare("SELECT p.*,r.KAMAR_id_kamar,k.*,r.USER_id_user FROM penyewaan p JOIN reservasi r ON r.id_reservasi=p.RESERVASI_id_reservasi JOIN kamar k ON k.id_kamar=r.KAMAR_id_kamar WHERE k.id_kamar=? AND r.USER_id_user=? AND p.status_penyewaan='AKTIF'"); $s->execute([$id,$u['id']]); $l=$s->fetch();
    echo '<section class="hero-banner compact"><h1 class="hero-title">Kelola <span class="hero-highlight">Kamar Saya</span></h1><p class="hero-subtitle">Pantau masa sewa, perpanjang kontrak, atau kirim laporan fasilitas.</p></section>';
    echo '<div class="app-window">';
    app_sidebar($page, $u, $pendingGlobal, $myActiveRoomId);
    echo '<div class="app-main">';
    if(!$l){http_response_code(403);echo '<div class="panel"><h2>Akses kamar ditolak atau tidak ada penyewaan aktif.</h2></div>';} else {
        echo '<div class="dash-topbar"><div class="dash-greeting"><h2>Kamar '.e($l['nomor_kamar']).' · '.e($l['tipe_kamar']).'</h2><p>'.rupiah($l['harga_sewa']).' / bulan · Status Kontrak Aktif</p></div></div>';

        echo '<div class="kpi-grid">';
        echo '<div class="kpi-card"><div class="kpi-head"><span class="kpi-title">Tanggal Mulai</span><span class="kpi-pill info">Aktif</span></div><div class="kpi-value money">'.dmy($l['tanggal_mulai']).'</div><div class="kpi-foot"><span class="kpi-compare">Awal kontrak</span><a class="kpi-details" href="#perpanjang">Details →</a></div></div>';
        echo '<div class="kpi-card"><div class="kpi-head"><span class="kpi-title">Tanggal Berakhir</span><span class="kpi-pill warn">Jatuh Tempo</span></div><div class="kpi-value money">'.dmy($l['tanggal_berakhir']).'</div><div class="kpi-foot"><span class="kpi-compare">Batas sewa</span><a class="kpi-details" href="#perpanjang">Details →</a></div></div>';
        echo '<div class="kpi-card"><div class="kpi-head"><span class="kpi-title">Durasi Kumulatif</span><span class="kpi-pill up">Total</span></div><div class="kpi-value">'.(int)$l['durasi_sewa'].' bln</div><div class="kpi-foot"><span class="kpi-compare">Akumulasi sewa</span><a class="kpi-details" href="#perpanjang">Details →</a></div></div>';
        echo '<div class="kpi-card"><div class="kpi-head"><span class="kpi-title">Tarif Bulanan</span><span class="kpi-pill lime">Tetap</span></div><div class="kpi-value money">'.rupiah($l['harga_sewa']).'</div><div class="kpi-foot"><span class="kpi-compare">Per bulan</span><a class="kpi-details" href="#lapor">Details →</a></div></div>';
        echo '</div>';

        echo '<div class="panel" id="perpanjang"><h3>Perpanjang kontrak</h3><form method="post" class="inlineform">';csrf_input();echo '<input type="hidden" name="action" value="extend"><input type="hidden" name="lease_id" value="'.$l['id_penyewaan'].'"><select name="durasi"><option value="1">1 bulan</option><option value="2">2 bulan</option><option value="3">3 bulan</option></select><select name="metode">';
        foreach($pdo->query("SELECT * FROM metode_pembayaran") as $m) echo '<option value="'.$m['id_metode'].'">'.e($m['jenis_metode'].' · '.$m['lokasi_pembayaran']).'</option>';
        echo '</select><button class="btn lime" name="hasil" value="BERHASIL">Perpanjang (simulasi berhasil)</button><button class="btn ghost" name="hasil" value="GAGAL">Simulasi gagal</button></form><hr id="lapor"><h3>Kirim laporan</h3><form method="post" enctype="multipart/form-data">';csrf_input();echo '<input type="hidden" name="action" value="report"><input type="hidden" name="lease_id" value="'.$l['id_penyewaan'].'"><label>Judul laporan</label><input name="judul" required><label>Deskripsi</label><textarea name="deskripsi" required></textarea><label>Foto (opsional, JPG/PNG maks. 2 MB)</label><input type="file" name="foto" accept=".jpg,.jpeg,.png"><button class="btn">Kirim laporan</button></form><hr><h3>Akhiri kontrak</h3><p class="muted">Laporan wajib diisi. Tidak ada refund.</p><form method="post" enctype="multipart/form-data">';csrf_input();echo '<input type="hidden" name="action" value="end_lease"><input type="hidden" name="lease_id" value="'.$l['id_penyewaan'].'"><label>Judul laporan akhir</label><input name="judul" required><label>Kondisi kamar / deskripsi</label><textarea name="deskripsi" required></textarea><label>Foto (opsional)</label><input type="file" name="foto" accept=".jpg,.jpeg,.png"><button class="btn danger" onclick="return confirm(\'Akhiri kontrak sekarang?\')">Akhiri Kontrak</button></form></div>';
        $s=$pdo->prepare("SELECT * FROM laporan WHERE USER_id_user=? AND KAMAR_id_kamar=? ORDER BY tanggal_laporan DESC");$s->execute([$u['id'],$id]);echo '<div class="sectionhead"><h2>Riwayat laporan</h2></div><div class="stack">';
        foreach($s as $rep) {
            $stClass = $rep['status_laporan']==='SELESAI' ? 'green' : ($rep['status_laporan']==='DIPROSES' ? 'blue' : 'yellow');
            echo '<article class="panel"><div class="sectionhead"><b>'.e($rep['judul_laporan']).'</b><span class="pill '.$stClass.'">'.e($rep['status_laporan']).'</span></div><p>'.nl2br(e($rep['deskripsi_laporan'])).'</p><small class="muted">'.dt($rep['tanggal_laporan']).'</small>'.($rep['catatan_penyelesaian']?'<p style="margin-top:8px"><b>Catatan:</b> '.e($rep['catatan_penyelesaian']).'</p>':'').'</article>';
        }
        echo '</div>';
    }
    echo '</div></div>';

} elseif($page==='admin') {
    $rooms=$pdo->query("SELECT k.*,u.nama_lengkap penyewa,p.tanggal_mulai,p.tanggal_berakhir FROM kamar k LEFT JOIN reservasi r ON r.KAMAR_id_kamar=k.id_kamar AND r.status_reservasi='DIKONFIRMASI' LEFT JOIN penyewaan p ON p.RESERVASI_id_reservasi=r.id_reservasi AND p.status_penyewaan='AKTIF' LEFT JOIN user u ON u.id_user=r.USER_id_user ORDER BY k.nomor_kamar")->fetchAll();
    $reservations=$pdo->query("SELECT r.*,u.nama_lengkap,k.nomor_kamar FROM reservasi r JOIN user u ON u.id_user=r.USER_id_user JOIN kamar k ON k.id_kamar=r.KAMAR_id_kamar WHERE r.status_reservasi='MENUNGGU' ORDER BY r.tanggal_reservasi ASC")->fetchAll();
    $approved=$pdo->query("SELECT r.*,u.nama_lengkap,k.nomor_kamar FROM reservasi r JOIN user u ON u.id_user=r.USER_id_user JOIN kamar k ON k.id_kamar=r.KAMAR_id_kamar WHERE r.status_reservasi='DISETUJUI' ORDER BY r.tanggal_reservasi")->fetchAll();

    $totalRooms = count($rooms);
    $availCount = 0; $rentedCount = 0; $maintCount = 0; $estRevenue = 0;
    foreach ($rooms as $rm) {
        if ($rm['status_kamar'] === 'TERSEDIA') $availCount++;
        elseif ($rm['status_kamar'] === 'DISEWA') { $rentedCount++; $estRevenue += (float)$rm['harga_sewa']; }
        else $maintCount++;
    }
    $occPct = $totalRooms > 0 ? round(($rentedCount / $totalRooms) * 100) : 0;
    $availPct = $totalRooms > 0 ? round(($availCount / $totalRooms) * 100) : 0;
    $maintPct = $totalRooms > 0 ? round(($maintCount / $totalRooms) * 100) : 0;

    echo '<section class="hero-banner compact"><h1 class="hero-title">Dashboard <span class="hero-highlight">Ibu Kos</span></h1><p class="hero-subtitle">Kelola unit kamar, persetujuan reservasi, dan okupansi bangunan secara terpusat.</p></section>';
    echo '<div class="app-window">';
    app_sidebar($page, $u, $pendingGlobal, $myActiveRoomId);
    echo '<div class="app-main">';

    echo '<div class="dash-topbar"><div class="dash-greeting"><h2>Halo, '.e($u['name']).'</h2><p>Ringkasan manajemen kamar &amp; reservasi aktif</p></div>';
    echo '<div class="dash-controls"><div class="search-pill"><i data-lucide="search"></i><input id="dashSearchInput" type="search" placeholder="Cari kamar atau penyewa..."></div>';
    echo '<select id="dashStatusFilter" class="filter-select-pill"><option value="">Semua Status</option><option value="TERSEDIA">Tersedia</option><option value="DISEWA">Disewa</option><option value="PERBAIKAN">Perbaikan</option></select>';
    echo '<button type="button" id="dashExportBtn" class="btn ghost small"><i data-lucide="download" style="width:14px;height:14px"></i>Export CSV</button>';
    echo '<a class="btn lime small" href="index.php?page=addroom"><i data-lucide="plus" style="width:14px;height:14px"></i>Tambah Kamar</a></div></div>';

    echo '<div class="kpi-grid">';
    echo '<div class="kpi-card"><div class="kpi-head"><span class="kpi-title">Okupansi Kamar</span><span class="kpi-pill up">'.$occPct.'%</span></div><div class="kpi-value">'.$rentedCount.' / '.$totalRooms.'</div><div class="kpi-foot"><span class="kpi-compare">Kamar terisi</span><a class="kpi-details" href="#tabel-kamar">Details →</a></div></div>';
    echo '<div class="kpi-card"><div class="kpi-head"><span class="kpi-title">Estimasi Bulanan</span><span class="kpi-pill lime">Aktif</span></div><div class="kpi-value money">'.rupiah($estRevenue).'</div><div class="kpi-foot"><span class="kpi-compare">Dari unit disewa</span><a class="kpi-details" href="#tabel-kamar">Details →</a></div></div>';
    echo '<div class="kpi-card"><div class="kpi-head"><span class="kpi-title">Reservasi Masuk</span><span class="kpi-pill warn">Menunggu</span></div><div class="kpi-value">'.count($reservations).'</div><div class="kpi-foot"><span class="kpi-compare">Perlu konfirmasi</span><a class="kpi-details" href="#tabel-reservasi">Details →</a></div></div>';
    echo '<div class="kpi-card"><div class="kpi-head"><span class="kpi-title">Laporan Masuk</span><span class="kpi-pill info">Menunggu</span></div><div class="kpi-value">'.$pendingGlobal.'</div><div class="kpi-foot"><span class="kpi-compare">Keluhan penghuni</span><a class="kpi-details" href="index.php?page=reports">Details →</a></div></div>';
    echo '</div>';

    echo '<div class="chart-card"><div class="chart-header"><h3>Visualisasi Okupansi &amp; Status Unit</h3><span>'.$totalRooms.' Kamar Terdaftar</span></div><div class="bar-list">';
    echo '<div><div class="bar-item-head"><span>Disewa (Terisi)</span><small>'.$rentedCount.' kamar ('.$occPct.'%)</small></div><div class="bar-track"><div class="bar-fill" style="width:'.$occPct.'%"></div></div></div>';
    echo '<div><div class="bar-item-head"><span>Tersedia</span><small>'.$availCount.' kamar ('.$availPct.'%)</small></div><div class="bar-track"><div class="bar-fill" style="width:'.$availPct.'%"></div></div></div>';
    echo '<div><div class="bar-item-head"><span>Perbaikan</span><small>'.$maintCount.' kamar ('.$maintPct.'%)</small></div><div class="bar-track"><div class="bar-fill" style="width:'.$maintPct.'%"></div></div></div>';
    echo '</div></div>';

    echo '<div class="sectionhead" id="tabel-kamar"><h2>Manajemen kamar</h2><span class="pill">'.$totalRooms.' unit</span></div><div class="tablewrap"><table><thead><tr><th>Kamar</th><th>Tipe / Harga</th><th>Status</th><th>Penyewa aktif</th><th>Aksi</th></tr></thead><tbody>';
    foreach($rooms as $r){
        $st = $r['status_kamar']??'NULL';
        $stBadge = $st==='TERSEDIA' ? 'green' : ($st==='DISEWA' ? 'red' : 'yellow');
        $searchStr = strtolower($r['nomor_kamar'].' '.$r['tipe_kamar'].' '.$st.' '.($r['penyewa']??''));
        echo '<tr data-filter-item data-status="'.e($st).'" data-search="'.e($searchStr).'"><td><b>'.e($r['nomor_kamar']).'</b></td><td>'.e($r['tipe_kamar']).'<br><small class="muted">'.rupiah($r['harga_sewa']).'</small></td><td><span class="pill '.$stBadge.'">'.e($st).'</span></td><td>'.e($r['penyewa']??'-').($r['penyewa']?' · <small class="muted">'.dmy($r['tanggal_mulai']).' – '.dmy($r['tanggal_berakhir']).'</small>':'').'</td><td>';
        if($r['status_kamar']!=='DISEWA'){echo '<form method="post" class="inline">';csrf_input();echo '<input type="hidden" name="action" value="room_status"><input type="hidden" name="kamar_id" value="'.$r['id_kamar'].'"><select name="status"><option value="TERSEDIA"'.($r['status_kamar']==='TERSEDIA'?' selected':'').'>TERSEDIA</option><option value="PERBAIKAN"'.($r['status_kamar']==='PERBAIKAN'?' selected':'').'>PERBAIKAN</option></select><button class="btn small">Simpan</button></form>';}else echo '<span class="pill">Terkunci</span>'; echo '</td></tr>';
    }
    echo '</tbody></table></div>';

    echo '<div class="sectionhead" id="tabel-reservasi"><h2>Reservasi masuk</h2><span class="pill yellow">'.count($reservations).' menunggu</span></div><div class="tablewrap"><table><thead><tr><th>Pemesan</th><th>Kamar</th><th>Tanggal</th><th>Aksi</th></tr></thead><tbody>';
    if (!$reservations) {
        echo '<tr><td colspan="4" class="muted">Tidak ada reservasi yang menunggu persetujuan.</td></tr>';
    } else {
        foreach($reservations as $r){echo '<tr><td><b>'.e($r['nama_lengkap']).'</b></td><td>'.e($r['nomor_kamar']).'</td><td>'.dt($r['tanggal_reservasi']).'</td><td><form method="post" class="inline">';csrf_input();echo '<input type="hidden" name="reservasi_id" value="'.$r['id_reservasi'].'"><button class="btn lime small" name="action" value="approve">Setujui</button><button class="btn danger small" name="action" value="reject">Tolak</button></form></td></tr>';}
    }
    echo '</tbody></table></div>';

    echo '<div class="sectionhead"><h2>Reservasi disetujui</h2><span class="pill blue">'.count($approved).' aktif</span></div><div class="stack">';
    if (!$approved) {
        echo '<div class="panel muted">Belum ada reservasi yang sedang menunggu pembayaran.</div>';
    } else {
        foreach($approved as $r) echo '<article class="panel"><b>'.e($r['nama_lengkap']).'</b> · Kamar <b>'.e($r['nomor_kamar']).'</b> · batas bayar <span class="pill blue">'.dt($r['batas_pembayaran']).'</span></article>';
    }
    echo '</div>';
    echo '</div></div>';

} elseif($page==='addroom') {
    echo '<section class="hero-banner compact"><h1 class="hero-title">Tambah <span class="hero-highlight">Kamar Baru</span></h1><p class="hero-subtitle">Tambahkan unit kamar baru lengkap dengan tarif dan foto.</p></section>';
    echo '<div class="app-window">';
    app_sidebar($page, $u, $pendingGlobal, $myActiveRoomId);
    echo '<div class="app-main">';
    echo '<section class="panel"><div class="sectionhead"><h2>Formulir Kamar Baru</h2><a class="btn ghost small" href="index.php?page=admin">← Kembali</a></div><form method="post" enctype="multipart/form-data">';csrf_input();echo '<input type="hidden" name="action" value="add_room"><label>Nomor kamar</label><input name="nomor_kamar" placeholder="Contoh: C01" required><label>Tipe kamar</label><input name="tipe_kamar" placeholder="Contoh: Premium AC" required><label>Harga sewa per bulan</label><input type="number" name="harga_sewa" min="1" step="0.01" placeholder="1200000" required><label>Fasilitas</label><textarea name="fasilitas" placeholder="Kasur, Lemari, Meja, AC..."></textarea><label>Deskripsi</label><textarea name="deskripsi" placeholder="Deskripsi singkat kamar..."></textarea><label>Foto JPG/PNG maks. 2 MB</label><input type="file" name="foto" accept=".jpg,.jpeg,.png"><button class="btn lime">Simpan kamar</button></form></section>';
    echo '</div></div>';

} elseif($page==='reports') {
    $reports=$pdo->query("SELECT l.*,u.nama_lengkap,k.nomor_kamar,k.status_kamar, (SELECT p.status_penyewaan FROM penyewaan p JOIN reservasi r2 ON r2.id_reservasi=p.RESERVASI_id_reservasi WHERE r2.USER_id_user=l.USER_id_user AND r2.KAMAR_id_kamar=l.KAMAR_id_kamar ORDER BY p.id_penyewaan DESC LIMIT 1) lease_status FROM laporan l JOIN user u ON u.id_user=l.USER_id_user JOIN kamar k ON k.id_kamar=l.KAMAR_id_kamar ORDER BY l.tanggal_laporan DESC")->fetchAll();
    $pending=(int)$pdo->query("SELECT COUNT(*) FROM laporan WHERE status_laporan='MENUNGGU'")->fetchColumn();
    $totalRep = count($reports);
    $procRep = 0; $doneRep = 0;
    foreach ($reports as $rp) {
        if ($rp['status_laporan'] === 'DIPROSES') $procRep++;
        elseif ($rp['status_laporan'] === 'SELESAI') $doneRep++;
    }

    echo '<section class="hero-banner compact"><h1 class="hero-title">Laporan <span class="hero-highlight">Penghuni</span></h1><p class="hero-subtitle">Tindak lanjuti keluhan fasilitas dan catat penyelesaian dengan rapi.</p></section>';
    echo '<div class="app-window">';
    app_sidebar($page, $u, $pendingGlobal, $myActiveRoomId);
    echo '<div class="app-main">';

    echo '<div class="dash-topbar"><div class="dash-greeting"><h2>Daftar Laporan Masuk</h2><p>Pantau dan selesaikan laporan dari penghuni kos</p></div>';
    echo '<div class="dash-controls"><div class="search-pill"><i data-lucide="search"></i><input id="dashSearchInput" type="search" placeholder="Cari judul, penghuni, kamar..."></div>';
    echo '<select id="dashStatusFilter" class="filter-select-pill"><option value="">Semua Status</option><option value="MENUNGGU">Menunggu</option><option value="DIPROSES">Diproses</option><option value="SELESAI">Selesai</option></select></div></div>';

    echo '<div class="kpi-grid">';
    echo '<div class="kpi-card"><div class="kpi-head"><span class="kpi-title">Total Laporan</span><span class="kpi-pill info">Semua</span></div><div class="kpi-value">'.$totalRep.'</div><div class="kpi-foot"><span class="kpi-compare">Riwayat laporan</span><a class="kpi-details" href="#list-laporan">Details →</a></div></div>';
    echo '<div class="kpi-card"><div class="kpi-head"><span class="kpi-title">Menunggu</span><span class="kpi-pill warn">Prioritas</span></div><div class="kpi-value">'.$pending.'</div><div class="kpi-foot"><span class="kpi-compare">Belum ditangani</span><a class="kpi-details" href="#list-laporan">Details →</a></div></div>';
    echo '<div class="kpi-card"><div class="kpi-head"><span class="kpi-title">Diproses</span><span class="kpi-pill info">Aktif</span></div><div class="kpi-value">'.$procRep.'</div><div class="kpi-foot"><span class="kpi-compare">Sedang dikerjakan</span><a class="kpi-details" href="#list-laporan">Details →</a></div></div>';
    echo '<div class="kpi-card"><div class="kpi-head"><span class="kpi-title">Selesai</span><span class="kpi-pill up">Tuntas</span></div><div class="kpi-value">'.$doneRep.'</div><div class="kpi-foot"><span class="kpi-compare">Sudah diselesaikan</span><a class="kpi-details" href="#list-laporan">Details →</a></div></div>';
    echo '</div>';

    echo '<div class="sectionhead" id="list-laporan"><h2>Laporan penghuni</h2><span class="pill yellow">'.$pending.' menunggu</span></div><div class="stack">';
    foreach($reports as $r){
        $stClass = $r['status_laporan']==='SELESAI' ? 'green' : ($r['status_laporan']==='DIPROSES' ? 'blue' : 'yellow');
        $searchStr = strtolower($r['judul_laporan'].' '.$r['nama_lengkap'].' '.$r['nomor_kamar'].' '.$r['status_laporan']);
        echo '<article class="panel" data-filter-item data-status="'.e($r['status_laporan']).'" data-search="'.e($searchStr).'"><div class="sectionhead"><h3>'.e($r['judul_laporan']).'</h3><span class="pill '.$stClass.'">'.e($r['status_laporan']).'</span></div><p>'.nl2br(e($r['deskripsi_laporan'])).'</p><small class="muted">'.e($r['nama_lengkap']).' · Kamar '.e($r['nomor_kamar']).' · '.dt($r['tanggal_laporan']).'</small><p class="muted">Status kamar saat ini: <b>'.e($r['status_kamar']??'NULL').'</b> · Penyewaan terakhir pelapor: <b>'.e($r['lease_status']??'-').'</b></p>';
        if($r['foto_laporan']) echo '<p><a class="btn ghost small" href="'.e($r['foto_laporan']).'" target="_blank"><i data-lucide="image" style="width:14px;height:14px"></i>Lihat foto laporan</a></p>';
        if($r['status_laporan']!=='SELESAI'){echo '<form method="post" class="inlineform">';csrf_input();echo '<input type="hidden" name="action" value="report_status"><input type="hidden" name="laporan_id" value="'.$r['id_laporan'].'"><button class="btn small" name="status" value="DIPROSES">Proses</button><input name="catatan" placeholder="Catatan penyelesaian"><button class="btn lime small" name="status" value="SELESAI">Selesaikan</button></form>';} elseif($r['catatan_penyelesaian']) echo '<p><b>Catatan penyelesaian:</b> '.e($r['catatan_penyelesaian']).'</p>';
        echo '</article>';
    }
    echo '</div>';
    echo '</div></div>';

} else {
    http_response_code(404);
    echo '<section class="auth"><h1>404</h1><p>Halaman tidak ditemukan.</p><a class="btn lime" href="index.php">Kembali ke Lobby</a></section>';
}
footer_ui();
