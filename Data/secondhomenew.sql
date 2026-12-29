-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Máy chủ: 127.0.0.1:3308
-- Thời gian đã tạo: Th10 03, 2026 lúc 09:09 AM
-- Phiên bản máy phục vụ: 10.4.32-MariaDB
-- Phiên bản PHP: 8.0.30

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Cơ sở dữ liệu: `secondhomenew`
--

-- --------------------------------------------------------

--
-- Cấu trúc bảng cho bảng `amenity`
--

CREATE TABLE `amenity` (
  `amenityID` int(11) NOT NULL,
  `amenityName` varchar(100) NOT NULL,
  `iconClass` varchar(80) NOT NULL DEFAULT 'fa-solid fa-circle-check',
  `sortOrder` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Đang đổ dữ liệu cho bảng `amenity`
--

INSERT INTO `amenity` (`amenityID`, `amenityName`, `iconClass`, `sortOrder`) VALUES
(1, 'Máy lạnh', 'fa-solid fa-snowflake', 1),
(2, 'Gác lửng', 'fa-solid fa-layer-group', 2),
(3, 'WC riêng', 'fa-solid fa-bath', 3),
(4, 'Kệ bếp nấu ăn', 'fa-solid fa-kitchen-set', 4),
(5, 'Wifi tốc độ cao', 'fa-solid fa-wifi', 5),
(6, 'Máy giặt', 'fa-solid fa-soap', 6),
(7, 'Tủ lạnh', 'fa-solid fa-temperature-low', 7),
(8, 'Ban công / Cửa sổ', 'fa-solid fa-wind', 8),
(9, 'Chỗ để xe rộng', 'fa-solid fa-motorcycle', 9),
(10, 'Giờ giấc tự do', 'fa-solid fa-clock', 10);

-- --------------------------------------------------------

--
-- Cấu trúc bảng cho bảng `auditlog`
--

CREATE TABLE `auditlog` (
  `logID` int(11) NOT NULL,
  `userID` int(11) DEFAULT NULL,
  `action` varchar(100) NOT NULL,
  `ipAddress` varchar(45) DEFAULT NULL,
  `changeDetails` text DEFAULT NULL,
  `timestamp` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Cấu trúc bảng cho bảng `contract`
--

CREATE TABLE `contract` (
  `contractID` int(11) NOT NULL,
  `roomID` int(11) NOT NULL,
  `landlordID` int(11) NOT NULL,
  `tenantID` int(11) NOT NULL,
  `deposit` decimal(15,2) NOT NULL,
  `rentPrice` decimal(15,2) NOT NULL,
  `paymentCycle` int(11) NOT NULL DEFAULT 1,
  `dayStart` date NOT NULL,
  `dayEnd` date DEFAULT NULL,
  `otpCode` varchar(20) DEFAULT NULL,
  `pdfUrl` varchar(255) DEFAULT NULL,
  `status` varchar(50) DEFAULT 'pending'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Cấu trúc bảng cho bảng `invoice`
--

CREATE TABLE `invoice` (
  `invoiceID` int(11) NOT NULL,
  `contractID` int(11) NOT NULL,
  `billingMonth` varchar(20) NOT NULL,
  `oldElectricity` int(11) NOT NULL DEFAULT 0,
  `newElectricity` int(11) NOT NULL DEFAULT 0,
  `electricityPrice` decimal(15,2) NOT NULL DEFAULT 0.00,
  `oldWater` int(11) NOT NULL DEFAULT 0,
  `newWater` int(11) NOT NULL DEFAULT 0,
  `waterPrice` decimal(15,2) NOT NULL DEFAULT 0.00,
  `additionalCharges` decimal(15,2) DEFAULT 0.00,
  `totalAmount` decimal(15,2) NOT NULL DEFAULT 0.00,
  `qrMomoUrl` varchar(255) DEFAULT NULL,
  `transactionCode` varchar(100) DEFAULT NULL,
  `paidAt` datetime DEFAULT NULL,
  `status` varchar(50) DEFAULT 'unpaid'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Cấu trúc bảng cho bảng `landlord_bank`
--

CREATE TABLE `landlord_bank` (
  `bankConfigID` int(11) NOT NULL,
  `landlordID` int(11) NOT NULL,
  `bankCode` varchar(30) NOT NULL,
  `accountNumber` varchar(50) NOT NULL,
  `accountName` varchar(150) NOT NULL DEFAULT '',
  `updatedAt` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Cấu trúc bảng cho bảng `landlord_payout`
--

CREATE TABLE `landlord_payout` (
  `payoutID` int(11) NOT NULL,
  `landlordID` int(11) NOT NULL,
  `billingMonth` varchar(20) NOT NULL,
  `invoiceIds` text NOT NULL,
  `invoiceCount` int(11) NOT NULL DEFAULT 0,
  `grossAmount` decimal(15,2) NOT NULL DEFAULT 0.00,
  `feePercent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `feeAmount` decimal(15,2) NOT NULL DEFAULT 0.00,
  `netAmount` decimal(15,2) NOT NULL DEFAULT 0.00,
  `bankCode` varchar(30) NOT NULL,
  `accountNumber` varchar(50) NOT NULL,
  `accountName` varchar(150) NOT NULL DEFAULT '',
  `transferRef` varchar(120) DEFAULT NULL,
  `receiptImage` varchar(255) DEFAULT NULL,
  `note` text DEFAULT NULL,
  `paidByAdminID` int(11) DEFAULT NULL,
  `paidAt` datetime DEFAULT current_timestamp(),
  `status` varchar(30) NOT NULL DEFAULT 'completed'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Cấu trúc bảng cho bảng `media`
--

CREATE TABLE `media` (
  `mediaID` int(11) NOT NULL,
  `motelID` int(11) DEFAULT NULL,
  `roomID` int(11) DEFAULT NULL,
  `ticketID` int(11) DEFAULT NULL,
  `fileType` varchar(50) NOT NULL,
  `fileUrl` varchar(255) NOT NULL,
  `isThumbnail` tinyint(1) DEFAULT 0,
  `uploadedAt` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Cấu trúc bảng cho bảng `motel`
--

CREATE TABLE `motel` (
  `motelID` int(11) NOT NULL,
  `landlordID` int(11) NOT NULL,
  `motelName` varchar(200) NOT NULL,
  `address` varchar(255) NOT NULL,
  `latitude` decimal(10,8) DEFAULT NULL,
  `longitude` decimal(11,8) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `approvalStatus` varchar(50) DEFAULT 'pending',
  `rejectReason` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Cấu trúc bảng cho bảng `notification`
--

CREATE TABLE `notification` (
  `notifyID` int(11) NOT NULL,
  `recipientID` int(11) NOT NULL,
  `title` varchar(200) NOT NULL,
  `content` text NOT NULL,
  `isRead` tinyint(1) DEFAULT 0,
  `createdAt` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Cấu trúc bảng cho bảng `payment_transaction`
--

CREATE TABLE `payment_transaction` (
  `transactionID` int(11) NOT NULL,
  `invoiceID` int(11) NOT NULL,
  `gateway` varchar(60) NOT NULL DEFAULT 'SePay',
  `transactionCode` varchar(100) NOT NULL,
  `transferAmount` decimal(15,2) NOT NULL DEFAULT 0.00,
  `transferContent` varchar(255) DEFAULT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'success',
  `rawPayload` text DEFAULT NULL,
  `createdAt` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Cấu trúc bảng cho bảng `review`
--

CREATE TABLE `review` (
  `reviewID` int(11) NOT NULL,
  `reviewerID` int(11) NOT NULL,
  `motelID` int(11) DEFAULT NULL,
  `targetUserID` int(11) DEFAULT NULL,
  `rating` int(11) NOT NULL CHECK (`rating` between 1 and 5),
  `comment` text DEFAULT NULL,
  `landlordReply` text DEFAULT NULL,
  `repliedAt` datetime DEFAULT NULL,
  `createdAt` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Cấu trúc bảng cho bảng `role`
--

CREATE TABLE `role` (
  `roleID` int(11) NOT NULL,
  `roleName` varchar(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Đang đổ dữ liệu cho bảng `role`
--

INSERT INTO `role` (`roleID`, `roleName`) VALUES
(1, 'Admin'),
(2, 'Landlord'),
(3, 'Tenant');

-- --------------------------------------------------------

--
-- Cấu trúc bảng cho bảng `room`
--

CREATE TABLE `room` (
  `roomID` int(11) NOT NULL,
  `motelID` int(11) NOT NULL,
  `roomName` varchar(100) NOT NULL,
  `price` decimal(15,2) NOT NULL,
  `area` float NOT NULL,
  `status` varchar(50) DEFAULT 'available',
  `deletedAt` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Cấu trúc bảng cho bảng `room_amenity`
--

CREATE TABLE `room_amenity` (
  `roomID` int(11) NOT NULL,
  `amenityID` int(11) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Cấu trúc bảng cho bảng `searchalert`
--

CREATE TABLE `searchalert` (
  `alertID` int(11) NOT NULL,
  `tenantID` int(11) NOT NULL,
  `desiredLocation` varchar(255) DEFAULT NULL,
  `maxPrice` decimal(15,2) DEFAULT NULL,
  `minArea` float DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Cấu trúc bảng cho bảng `ticket`
--

CREATE TABLE `ticket` (
  `ticketID` int(11) NOT NULL,
  `roomID` int(11) NOT NULL,
  `tenantID` int(11) NOT NULL,
  `title` varchar(200) NOT NULL,
  `issueDetails` text NOT NULL,
  `landlordReply` text DEFAULT NULL,
  `costBearer` varchar(50) DEFAULT NULL,
  `repairCost` decimal(15,2) DEFAULT 0.00,
  `tenantSharePercent` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `billedInvoiceID` int(11) DEFAULT NULL,
  `status` varchar(50) DEFAULT 'open'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Cấu trúc bảng cho bảng `user`
--

CREATE TABLE `user` (
  `userID` int(11) NOT NULL,
  `roleID` int(11) NOT NULL,
  `username` varchar(100) NOT NULL,
  `password` varchar(255) NOT NULL,
  `fullName` varchar(150) NOT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `email` varchar(150) NOT NULL,
  `cccd` varchar(20) DEFAULT NULL,
  `cccdImage` varchar(255) DEFAULT NULL,
  `googleID` varchar(255) DEFAULT NULL,
  `status` varchar(50) DEFAULT 'pending'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Chỉ mục cho các bảng đã đổ
--

--
-- Chỉ mục cho bảng `amenity`
--
ALTER TABLE `amenity`
  ADD PRIMARY KEY (`amenityID`),
  ADD UNIQUE KEY `uq_amenity_name` (`amenityName`);

--
-- Chỉ mục cho bảng `auditlog`
--
ALTER TABLE `auditlog`
  ADD PRIMARY KEY (`logID`),
  ADD KEY `fk_log_user` (`userID`),
  ADD KEY `idx_log_action` (`action`),
  ADD KEY `idx_log_timestamp` (`timestamp`);

--
-- Chỉ mục cho bảng `contract`
--
ALTER TABLE `contract`
  ADD PRIMARY KEY (`contractID`),
  ADD KEY `fk_contract_room` (`roomID`),
  ADD KEY `fk_contract_landlord` (`landlordID`),
  ADD KEY `fk_contract_tenant` (`tenantID`);

--
-- Chỉ mục cho bảng `invoice`
--
ALTER TABLE `invoice`
  ADD PRIMARY KEY (`invoiceID`),
  ADD UNIQUE KEY `uq_invoice_transaction_code` (`transactionCode`),
  ADD KEY `fk_invoice_contract` (`contractID`),
  ADD KEY `idx_invoice_billing_month` (`billingMonth`),
  ADD KEY `idx_invoice_status` (`status`);

--
-- Chỉ mục cho bảng `landlord_bank`
--
ALTER TABLE `landlord_bank`
  ADD PRIMARY KEY (`bankConfigID`),
  ADD UNIQUE KEY `uq_landlord_bank_owner` (`landlordID`);

--
-- Chỉ mục cho bảng `landlord_payout`
--
ALTER TABLE `landlord_payout`
  ADD PRIMARY KEY (`payoutID`),
  ADD KEY `fk_payout_landlord` (`landlordID`),
  ADD KEY `fk_payout_admin` (`paidByAdminID`),
  ADD KEY `idx_payout_month` (`billingMonth`);

--
-- Chỉ mục cho bảng `media`
--
ALTER TABLE `media`
  ADD PRIMARY KEY (`mediaID`),
  ADD KEY `fk_media_motel` (`motelID`),
  ADD KEY `fk_media_room` (`roomID`),
  ADD KEY `fk_media_ticket` (`ticketID`);

--
-- Chỉ mục cho bảng `motel`
--
ALTER TABLE `motel`
  ADD PRIMARY KEY (`motelID`),
  ADD KEY `fk_motel_landlord` (`landlordID`),
  ADD KEY `idx_motel_approval_status` (`approvalStatus`),
  ADD KEY `idx_motel_coords` (`latitude`,`longitude`);

--
-- Chỉ mục cho bảng `notification`
--
ALTER TABLE `notification`
  ADD PRIMARY KEY (`notifyID`),
  ADD KEY `fk_notify_recipient` (`recipientID`),
  ADD KEY `idx_notify_recipient_read` (`recipientID`,`isRead`);

--
-- Chỉ mục cho bảng `payment_transaction`
--
ALTER TABLE `payment_transaction`
  ADD PRIMARY KEY (`transactionID`),
  ADD KEY `fk_pt_invoice` (`invoiceID`),
  ADD KEY `idx_pt_tx_code` (`transactionCode`),
  ADD KEY `idx_pt_status` (`status`);

--
-- Chỉ mục cho bảng `review`
--
ALTER TABLE `review`
  ADD PRIMARY KEY (`reviewID`),
  ADD KEY `fk_review_reviewer` (`reviewerID`),
  ADD KEY `fk_review_motel` (`motelID`),
  ADD KEY `fk_review_target_user` (`targetUserID`);

--
-- Chỉ mục cho bảng `role`
--
ALTER TABLE `role`
  ADD PRIMARY KEY (`roleID`);

--
-- Chỉ mục cho bảng `room`
--
ALTER TABLE `room`
  ADD PRIMARY KEY (`roomID`),
  ADD KEY `fk_room_motel` (`motelID`),
  ADD KEY `idx_room_status` (`status`),
  ADD KEY `idx_room_deleted_at` (`deletedAt`),
  ADD KEY `idx_room_price` (`price`),
  ADD KEY `idx_room_area` (`area`);

--
-- Chỉ mục cho bảng `room_amenity`
--
ALTER TABLE `room_amenity`
  ADD PRIMARY KEY (`roomID`,`amenityID`),
  ADD KEY `fk_ra_amenity` (`amenityID`);

--
-- Chỉ mục cho bảng `searchalert`
--
ALTER TABLE `searchalert`
  ADD PRIMARY KEY (`alertID`),
  ADD KEY `fk_alert_tenant` (`tenantID`);

--
-- Chỉ mục cho bảng `ticket`
--
ALTER TABLE `ticket`
  ADD PRIMARY KEY (`ticketID`),
  ADD KEY `fk_ticket_room` (`roomID`),
  ADD KEY `fk_ticket_tenant` (`tenantID`),
  ADD KEY `fk_ticket_billed_invoice` (`billedInvoiceID`);

--
-- Chỉ mục cho bảng `user`
--
ALTER TABLE `user`
  ADD PRIMARY KEY (`userID`),
  ADD UNIQUE KEY `username` (`username`),
  ADD UNIQUE KEY `email` (`email`),
  ADD KEY `fk_user_role` (`roleID`);

--
-- AUTO_INCREMENT cho các bảng đã đổ
--

--
-- AUTO_INCREMENT cho bảng `amenity`
--
ALTER TABLE `amenity`
  MODIFY `amenityID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=11;

--
-- AUTO_INCREMENT cho bảng `auditlog`
--
ALTER TABLE `auditlog`
  MODIFY `logID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT cho bảng `contract`
--
ALTER TABLE `contract`
  MODIFY `contractID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT cho bảng `invoice`
--
ALTER TABLE `invoice`
  MODIFY `invoiceID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT cho bảng `landlord_bank`
--
ALTER TABLE `landlord_bank`
  MODIFY `bankConfigID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT cho bảng `landlord_payout`
--
ALTER TABLE `landlord_payout`
  MODIFY `payoutID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT cho bảng `media`
--
ALTER TABLE `media`
  MODIFY `mediaID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT cho bảng `motel`
--
ALTER TABLE `motel`
  MODIFY `motelID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT cho bảng `notification`
--
ALTER TABLE `notification`
  MODIFY `notifyID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT cho bảng `payment_transaction`
--
ALTER TABLE `payment_transaction`
  MODIFY `transactionID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT cho bảng `review`
--
ALTER TABLE `review`
  MODIFY `reviewID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT cho bảng `role`
--
ALTER TABLE `role`
  MODIFY `roleID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT cho bảng `room`
--
ALTER TABLE `room`
  MODIFY `roomID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT cho bảng `searchalert`
--
ALTER TABLE `searchalert`
  MODIFY `alertID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT cho bảng `ticket`
--
ALTER TABLE `ticket`
  MODIFY `ticketID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT cho bảng `user`
--
ALTER TABLE `user`
  MODIFY `userID` int(11) NOT NULL AUTO_INCREMENT;

--
-- Các ràng buộc cho các bảng đã đổ
--

--
-- Các ràng buộc cho bảng `auditlog`
--
ALTER TABLE `auditlog`
  ADD CONSTRAINT `fk_log_user` FOREIGN KEY (`userID`) REFERENCES `user` (`userID`) ON DELETE SET NULL ON UPDATE CASCADE;

--
-- Các ràng buộc cho bảng `contract`
--
ALTER TABLE `contract`
  ADD CONSTRAINT `fk_contract_landlord` FOREIGN KEY (`landlordID`) REFERENCES `user` (`userID`) ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_contract_room` FOREIGN KEY (`roomID`) REFERENCES `room` (`roomID`) ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_contract_tenant` FOREIGN KEY (`tenantID`) REFERENCES `user` (`userID`) ON UPDATE CASCADE;

--
-- Các ràng buộc cho bảng `invoice`
--
ALTER TABLE `invoice`
  ADD CONSTRAINT `fk_invoice_contract` FOREIGN KEY (`contractID`) REFERENCES `contract` (`contractID`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Các ràng buộc cho bảng `landlord_bank`
--
ALTER TABLE `landlord_bank`
  ADD CONSTRAINT `fk_landlord_bank_user` FOREIGN KEY (`landlordID`) REFERENCES `user` (`userID`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Các ràng buộc cho bảng `landlord_payout`
--
ALTER TABLE `landlord_payout`
  ADD CONSTRAINT `fk_payout_admin` FOREIGN KEY (`paidByAdminID`) REFERENCES `user` (`userID`) ON DELETE SET NULL ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_payout_landlord` FOREIGN KEY (`landlordID`) REFERENCES `user` (`userID`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Các ràng buộc cho bảng `media`
--
ALTER TABLE `media`
  ADD CONSTRAINT `fk_media_motel` FOREIGN KEY (`motelID`) REFERENCES `motel` (`motelID`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_media_room` FOREIGN KEY (`roomID`) REFERENCES `room` (`roomID`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_media_ticket` FOREIGN KEY (`ticketID`) REFERENCES `ticket` (`ticketID`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Các ràng buộc cho bảng `motel`
--
ALTER TABLE `motel`
  ADD CONSTRAINT `fk_motel_landlord` FOREIGN KEY (`landlordID`) REFERENCES `user` (`userID`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Các ràng buộc cho bảng `notification`
--
ALTER TABLE `notification`
  ADD CONSTRAINT `fk_notify_recipient` FOREIGN KEY (`recipientID`) REFERENCES `user` (`userID`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Các ràng buộc cho bảng `payment_transaction`
--
ALTER TABLE `payment_transaction`
  ADD CONSTRAINT `fk_pt_invoice` FOREIGN KEY (`invoiceID`) REFERENCES `invoice` (`invoiceID`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Các ràng buộc cho bảng `review`
--
ALTER TABLE `review`
  ADD CONSTRAINT `fk_review_motel` FOREIGN KEY (`motelID`) REFERENCES `motel` (`motelID`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_review_reviewer` FOREIGN KEY (`reviewerID`) REFERENCES `user` (`userID`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_review_target_user` FOREIGN KEY (`targetUserID`) REFERENCES `user` (`userID`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Các ràng buộc cho bảng `room`
--
ALTER TABLE `room`
  ADD CONSTRAINT `fk_room_motel` FOREIGN KEY (`motelID`) REFERENCES `motel` (`motelID`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Các ràng buộc cho bảng `room_amenity`
--
ALTER TABLE `room_amenity`
  ADD CONSTRAINT `fk_ra_amenity` FOREIGN KEY (`amenityID`) REFERENCES `amenity` (`amenityID`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_ra_room` FOREIGN KEY (`roomID`) REFERENCES `room` (`roomID`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Các ràng buộc cho bảng `searchalert`
--
ALTER TABLE `searchalert`
  ADD CONSTRAINT `fk_alert_tenant` FOREIGN KEY (`tenantID`) REFERENCES `user` (`userID`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Các ràng buộc cho bảng `ticket`
--
ALTER TABLE `ticket`
  ADD CONSTRAINT `fk_ticket_room` FOREIGN KEY (`roomID`) REFERENCES `room` (`roomID`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_ticket_tenant` FOREIGN KEY (`tenantID`) REFERENCES `user` (`userID`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_ticket_billed_invoice` FOREIGN KEY (`billedInvoiceID`) REFERENCES `invoice` (`invoiceID`) ON DELETE SET NULL ON UPDATE CASCADE;

--
-- Các ràng buộc cho bảng `user`
--
ALTER TABLE `user`
  ADD CONSTRAINT `fk_user_role` FOREIGN KEY (`roleID`) REFERENCES `role` (`roleID`) ON UPDATE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
