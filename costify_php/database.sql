-- phpMyAdmin SQL Dump
-- version 5.2.0
-- https://www.phpmyadmin.net/
--
-- Host: localhost:3306
-- Generation Time: Dec 06, 2026 at 05:15 AM
-- Server version: 8.0.30
-- PHP Version: 8.1.10

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `costify`
--

-- --------------------------------------------------------

--
-- Table structure for table `kamar`
--

CREATE TABLE `kamar` (
  `id_kamar` bigint NOT NULL,
  `nomor_kamar` varchar(20) NOT NULL,
  `tipe_kamar` varchar(50) NOT NULL,
  `harga_sewa` decimal(12,2) NOT NULL,
  `fasilitas` text,
  `deskripsi` text,
  `foto_kamar` varchar(255) DEFAULT NULL,
  `status_kamar` enum('TERSEDIA','DISEWA','PERBAIKAN') DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

--
-- Dumping data for table `kamar`
--

INSERT INTO `kamar` (`id_kamar`, `nomor_kamar`, `tipe_kamar`, `harga_sewa`, `fasilitas`, `deskripsi`, `foto_kamar`, `status_kamar`) VALUES
(1, 'A01', 'Standar', '800000.00', 'Kasur, Lemari, Meja, Kipas', 'Kamar standar lantai 1', 'a01.jpg', 'DISEWA'),
(2, 'A02', 'Standar', '800000.00', 'Kasur, Lemari, Meja, Kipas', 'Kamar standar lantai 1', 'a02.jpg', 'TERSEDIA'),
(3, 'B01', 'Premium', '1200000.00', 'Kasur, Lemari, Meja, AC', 'Kamar premium lantai 2', 'b01.jpg', 'TERSEDIA'),
(4, 'B02', 'Premium', '1200000.00', 'Kasur, Lemari, Meja, AC', 'Kamar sedang diperbaiki', 'b02.jpg', 'PERBAIKAN');

-- --------------------------------------------------------

--
-- Table structure for table `laporan`
--

CREATE TABLE `laporan` (
  `id_laporan` bigint NOT NULL,
  `judul_laporan` varchar(100) NOT NULL,
  `deskripsi_laporan` text NOT NULL,
  `foto_laporan` varchar(255) DEFAULT NULL,
  `tanggal_laporan` datetime NOT NULL,
  `status_laporan` enum('MENUNGGU','DIPROSES','SELESAI') NOT NULL,
  `catatan_penyelesaian` text,
  `USER_id_user` bigint NOT NULL,
  `KAMAR_id_kamar` bigint NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

--
-- Dumping data for table `laporan`
--

INSERT INTO `laporan` (`id_laporan`, `judul_laporan`, `deskripsi_laporan`, `foto_laporan`, `tanggal_laporan`, `status_laporan`, `catatan_penyelesaian`, `USER_id_user`, `KAMAR_id_kamar`) VALUES
(1, 'Lampu kamar mati', 'Lampu utama tidak menyala.', 'lampu.jpg', '2026-12-03 19:00:00', 'DIPROSES', NULL, 2, 1),
(2, 'Keran bocor', 'Keran wastafel terus menetes.', 'keran.jpg', '2026-12-03 20:00:00', 'MENUNGGU', NULL, 2, 1),
(3, 'Engsel lemari rusak', 'Engsel lemari sudah diperbaiki.', 'lemari.jpg', '2026-12-02 15:00:00', 'SELESAI', 'Engsel sudah diganti.', 3, 2);

-- --------------------------------------------------------

--
-- Table structure for table `metode_pembayaran`
--

CREATE TABLE `metode_pembayaran` (
  `id_metode` bigint NOT NULL,
  `jenis_metode` enum('TRANSFER','VIRTUAL_ACCOUNT','QRIS','E_WALLET') NOT NULL,
  `lokasi_pembayaran` varchar(100) NOT NULL,
  `kode_pembayaran` varchar(255) NOT NULL,
  `nama_pemilik` varchar(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

--
-- Dumping data for table `metode_pembayaran`
--

INSERT INTO `metode_pembayaran` (`id_metode`, `jenis_metode`, `lokasi_pembayaran`, `kode_pembayaran`, `nama_pemilik`) VALUES
(1, 'TRANSFER', 'BCA', '0000000001', 'Ibu Sari'),
(2, 'VIRTUAL_ACCOUNT', 'BCA', '8800000000000001', 'Ibu Sari'),
(3, 'QRIS', 'BCA', 'DUMMY_QRIS_001', 'Ibu Sari'),
(4, 'E_WALLET', 'DANA', '081234567801', 'Ibu Sari');

-- --------------------------------------------------------

--
-- Table structure for table `pembayaran`
--

CREATE TABLE `pembayaran` (
  `id_pembayaran` bigint NOT NULL,
  `jenis_pembayaran` enum('AWAL','PERPANJANGAN') NOT NULL,
  `kode_transaksi` varchar(100) NOT NULL,
  `jumlah_pembayaran` decimal(12,2) NOT NULL,
  `durasi_sewa` int NOT NULL,
  `tanggal_transaksi` datetime NOT NULL,
  `status_pembayaran` enum('BERHASIL','GAGAL','DIBATALKAN','KEDALUWARSA') NOT NULL,
  `RESERVASI_id_reservasi` bigint DEFAULT NULL,
  `PENYEWAAN_id_penyewaan` bigint DEFAULT NULL,
  `METODE_PEMBAYARAN_id_metode` bigint NOT NULL
) ;

--
-- Dumping data for table `pembayaran`
--

INSERT INTO `pembayaran` (`id_pembayaran`, `jenis_pembayaran`, `kode_transaksi`, `jumlah_pembayaran`, `durasi_sewa`, `tanggal_transaksi`, `status_pembayaran`, `RESERVASI_id_reservasi`, `PENYEWAAN_id_penyewaan`, `METODE_PEMBAYARAN_id_metode`) VALUES
(1, 'AWAL', 'TRX001', '2400000.00', 3, '2026-12-01 12:00:00', 'GAGAL', 1, NULL, 1),
(2, 'AWAL', 'TRX002', '2400000.00', 3, '2026-12-02 08:30:00', 'BERHASIL', 1, NULL, 3),
(3, 'PERPANJANGAN', 'TRX003', '800000.00', 1, '2027-02-20 10:00:00', 'BERHASIL', NULL, 1, 4);

-- --------------------------------------------------------

--
-- Table structure for table `penyewaan`
--

CREATE TABLE `penyewaan` (
  `id_penyewaan` bigint NOT NULL,
  `tanggal_mulai` date NOT NULL,
  `tanggal_berakhir` date NOT NULL,
  `durasi_sewa` int NOT NULL,
  `status_penyewaan` enum('AKTIF','SELESAI','DIBATALKAN') NOT NULL,
  `RESERVASI_id_reservasi` bigint NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

--
-- Dumping data for table `penyewaan`
--

INSERT INTO `penyewaan` (`id_penyewaan`, `tanggal_mulai`, `tanggal_berakhir`, `durasi_sewa`, `status_penyewaan`, `RESERVASI_id_reservasi`) VALUES
(1, '2026-12-02', '2027-03-02', 3, 'AKTIF', 1);

-- --------------------------------------------------------

--
-- Table structure for table `reservasi`
--

CREATE TABLE `reservasi` (
  `id_reservasi` bigint NOT NULL,
  `tanggal_reservasi` datetime NOT NULL,
  `tanggal_persetujuan` datetime DEFAULT NULL,
  `batas_pembayaran` datetime DEFAULT NULL,
  `status_reservasi` enum('MENUNGGU','DISETUJUI','DITOLAK','DIBATALKAN','KEDALUWARSA','DIKONFIRMASI') NOT NULL,
  `USER_id_user` bigint NOT NULL,
  `KAMAR_id_kamar` bigint NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

--
-- Dumping data for table `reservasi`
--

INSERT INTO `reservasi` (`id_reservasi`, `tanggal_reservasi`, `tanggal_persetujuan`, `batas_pembayaran`, `status_reservasi`, `USER_id_user`, `KAMAR_id_kamar`) VALUES
(1, '2026-12-01 10:00:00', '2026-12-01 11:00:00', '2026-12-02 11:00:00', 'DIKONFIRMASI', 2, 1),
(2, '2026-12-03 09:00:00', NULL, NULL, 'MENUNGGU', 3, 2),
(3, '2026-12-01 13:00:00', '2026-12-01 14:00:00', '2026-12-02 14:00:00', 'KEDALUWARSA', 4, 3);

-- --------------------------------------------------------

--
-- Table structure for table `user`
--

CREATE TABLE `user` (
  `id_user` bigint NOT NULL,
  `nama_lengkap` varchar(100) NOT NULL,
  `email` varchar(150) NOT NULL,
  `password` varchar(255) NOT NULL,
  `no_hp` varchar(20) DEFAULT NULL,
  `role` enum('ANAK_KOS','IBU_KOS') NOT NULL,
  `tanggal_dibuat` datetime DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

--
-- Dumping data for table `user`
--

INSERT INTO `user` (`id_user`, `nama_lengkap`, `email`, `password`, `no_hp`, `role`, `tanggal_dibuat`) VALUES
(1, 'Ibu Sari', 'ibusari@gmail.com', 'dummy_ibu', '081234567801', 'IBU_KOS', '2026-12-04 00:27:20'),
(2, 'Andi Pratama', 'andi@gmail.com', 'dummy_andi', '081234567802', 'ANAK_KOS', '2026-12-04 00:27:20'),
(3, 'Budi Santoso', 'budi@gmail.com', 'dummy_budi', '081234567803', 'ANAK_KOS', '2026-12-04 00:27:20'),
(4, 'Citra Amelia', 'citra@gmail.com', 'dummy_citra', '081234567804', 'ANAK_KOS', '2026-12-04 00:27:20');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `kamar`
--
ALTER TABLE `kamar`
  ADD PRIMARY KEY (`id_kamar`),
  ADD UNIQUE KEY `nomor_kamar` (`nomor_kamar`);

--
-- Indexes for table `laporan`
--
ALTER TABLE `laporan`
  ADD PRIMARY KEY (`id_laporan`),
  ADD KEY `USER_id_user` (`USER_id_user`),
  ADD KEY `KAMAR_id_kamar` (`KAMAR_id_kamar`);

--
-- Indexes for table `metode_pembayaran`
--
ALTER TABLE `metode_pembayaran`
  ADD PRIMARY KEY (`id_metode`);

--
-- Indexes for table `pembayaran`
--
ALTER TABLE `pembayaran`
  ADD PRIMARY KEY (`id_pembayaran`),
  ADD UNIQUE KEY `kode_transaksi` (`kode_transaksi`),
  ADD KEY `RESERVASI_id_reservasi` (`RESERVASI_id_reservasi`),
  ADD KEY `PENYEWAAN_id_penyewaan` (`PENYEWAAN_id_penyewaan`),
  ADD KEY `METODE_PEMBAYARAN_id_metode` (`METODE_PEMBAYARAN_id_metode`);

--
-- Indexes for table `penyewaan`
--
ALTER TABLE `penyewaan`
  ADD PRIMARY KEY (`id_penyewaan`),
  ADD UNIQUE KEY `RESERVASI_id_reservasi` (`RESERVASI_id_reservasi`);

--
-- Indexes for table `reservasi`
--
ALTER TABLE `reservasi`
  ADD PRIMARY KEY (`id_reservasi`),
  ADD KEY `USER_id_user` (`USER_id_user`),
  ADD KEY `KAMAR_id_kamar` (`KAMAR_id_kamar`);

--
-- Indexes for table `user`
--
ALTER TABLE `user`
  ADD PRIMARY KEY (`id_user`),
  ADD UNIQUE KEY `email` (`email`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `kamar`
--
ALTER TABLE `kamar`
  MODIFY `id_kamar` bigint NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `laporan`
--
ALTER TABLE `laporan`
  MODIFY `id_laporan` bigint NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `metode_pembayaran`
--
ALTER TABLE `metode_pembayaran`
  MODIFY `id_metode` bigint NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `pembayaran`
--
ALTER TABLE `pembayaran`
  MODIFY `id_pembayaran` bigint NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `penyewaan`
--
ALTER TABLE `penyewaan`
  MODIFY `id_penyewaan` bigint NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `reservasi`
--
ALTER TABLE `reservasi`
  MODIFY `id_reservasi` bigint NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `user`
--
ALTER TABLE `user`
  MODIFY `id_user` bigint NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `laporan`
--
ALTER TABLE `laporan`
  ADD CONSTRAINT `laporan_ibfk_1` FOREIGN KEY (`USER_id_user`) REFERENCES `user` (`id_user`),
  ADD CONSTRAINT `laporan_ibfk_2` FOREIGN KEY (`KAMAR_id_kamar`) REFERENCES `kamar` (`id_kamar`);

--
-- Constraints for table `pembayaran`
--
ALTER TABLE `pembayaran`
  ADD CONSTRAINT `pembayaran_ibfk_1` FOREIGN KEY (`RESERVASI_id_reservasi`) REFERENCES `reservasi` (`id_reservasi`),
  ADD CONSTRAINT `pembayaran_ibfk_2` FOREIGN KEY (`PENYEWAAN_id_penyewaan`) REFERENCES `penyewaan` (`id_penyewaan`),
  ADD CONSTRAINT `pembayaran_ibfk_3` FOREIGN KEY (`METODE_PEMBAYARAN_id_metode`) REFERENCES `metode_pembayaran` (`id_metode`);

--
-- Constraints for table `penyewaan`
--
ALTER TABLE `penyewaan`
  ADD CONSTRAINT `penyewaan_ibfk_1` FOREIGN KEY (`RESERVASI_id_reservasi`) REFERENCES `reservasi` (`id_reservasi`);

--
-- Constraints for table `reservasi`
--
ALTER TABLE `reservasi`
  ADD CONSTRAINT `reservasi_ibfk_1` FOREIGN KEY (`USER_id_user`) REFERENCES `user` (`id_user`),
  ADD CONSTRAINT `reservasi_ibfk_2` FOREIGN KEY (`KAMAR_id_kamar`) REFERENCES `kamar` (`id_kamar`);
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
