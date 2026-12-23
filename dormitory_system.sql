-- phpMyAdmin SQL Dump
-- version 5.2.3
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Dec 23, 2026 at 09:49 AM
-- Server version: 10.11.19-MariaDB
-- PHP Version: 8.3.37

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `dormitory_system`
--

-- --------------------------------------------------------

--
-- Table structure for table `admin`
--

CREATE TABLE `admin` (
  `AdminID` int(11) NOT NULL,
  `UserID` varchar(50) NOT NULL,
  `PasswordHash` varchar(255) NOT NULL,
  `BranchID` int(11) DEFAULT NULL,
  `FirstName` varchar(50) DEFAULT NULL,
  `LastName` varchar(50) DEFAULT NULL,
  `Title` varchar(20) DEFAULT NULL,
  `Email` varchar(100) DEFAULT NULL,
  `NationalID` varchar(20) DEFAULT NULL,
  `BankName` varchar(50) DEFAULT NULL,
  `BankAccountName` varchar(100) DEFAULT NULL,
  `BankAccount` varchar(20) DEFAULT NULL,
  `Signature` mediumtext DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `announcements`
--

CREATE TABLE `announcements` (
  `AnnouncementID` int(11) NOT NULL,
  `BranchID` int(11) NOT NULL,
  `UserID` int(11) DEFAULT NULL COMMENT 'NULL = ทั้งสาขา',
  `Title` varchar(150) NOT NULL,
  `Content` varchar(2000) NOT NULL,
  `PublishAt` datetime NOT NULL,
  `CreatedAt` datetime NOT NULL DEFAULT current_timestamp(),
  `NotifiedAt` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `bills`
--

CREATE TABLE `bills` (
  `BillID` int(11) NOT NULL,
  `BranchID` int(11) NOT NULL,
  `UserID` int(11) DEFAULT NULL,
  `RoomNumber` varchar(20) DEFAULT NULL,
  `BillMonth` varchar(7) NOT NULL,
  `IssueDate` date DEFAULT NULL,
  `DueDate` date DEFAULT NULL,
  `RoomRent` decimal(10,2) DEFAULT 0.00,
  `WaterUnit` decimal(10,2) DEFAULT 0.00,
  `WaterRate` decimal(10,2) DEFAULT 0.00,
  `ElectricUnit` decimal(10,2) DEFAULT 0.00,
  `ElectricRate` decimal(10,2) DEFAULT 0.00,
  `CommonFee` decimal(10,2) DEFAULT 0.00,
  `InternetFee` decimal(10,2) DEFAULT 0.00,
  `OtherFee` decimal(10,2) NOT NULL DEFAULT 0.00,
  `OtherFeeItems` text DEFAULT NULL,
  `Penalty` decimal(10,2) DEFAULT 0.00,
  `LateFeeRate` decimal(10,2) NOT NULL DEFAULT 0.00,
  `LateFeeDaily` tinyint(1) NOT NULL DEFAULT 0,
  `LateFee` decimal(10,2) NOT NULL DEFAULT 0.00,
  `TotalAmount` decimal(10,2) DEFAULT 0.00,
  `Status` enum('Unpaid','Pending','Paid') DEFAULT 'Unpaid',
  `CreatedAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `Reminded` tinyint(4) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `branches`
--

CREATE TABLE `branches` (
  `BranchID` int(11) NOT NULL,
  `AdminID` int(11) DEFAULT NULL,
  `BranchName` varchar(100) NOT NULL,
  `Name` varchar(100) NOT NULL,
  `Address` text DEFAULT NULL,
  `Phone` varchar(20) DEFAULT NULL,
  `Email` varchar(100) DEFAULT NULL,
  `WaterRate` decimal(10,2) NOT NULL DEFAULT 18.00,
  `ElectricRate` decimal(10,2) NOT NULL DEFAULT 7.00,
  `DueDay` tinyint(4) NOT NULL DEFAULT 5,
  `LateFeeRate` decimal(10,2) NOT NULL DEFAULT 100.00,
  `LateFeeDaily` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `documents`
--

CREATE TABLE `documents` (
  `DocumentID` int(11) NOT NULL,
  `UserID` int(11) NOT NULL,
  `DocType` varchar(50) NOT NULL,
  `OriginalName` varchar(200) NOT NULL,
  `FileName` varchar(100) NOT NULL,
  `FileSize` int(11) NOT NULL,
  `UploadedAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `ContractText` mediumtext DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `meter_readings`
--

CREATE TABLE `meter_readings` (
  `ReadingID` int(11) NOT NULL,
  `BranchID` int(11) NOT NULL,
  `UserID` int(11) DEFAULT NULL,
  `RoomNumber` varchar(20) DEFAULT NULL,
  `ReadingDate` date NOT NULL,
  `PrevWater` decimal(10,2) DEFAULT 0.00,
  `CurrWater` decimal(10,2) DEFAULT 0.00,
  `WaterUsed` decimal(10,2) DEFAULT 0.00,
  `PrevElectric` decimal(10,2) DEFAULT 0.00,
  `CurrElectric` decimal(10,2) DEFAULT 0.00,
  `ElectricUsed` decimal(10,2) DEFAULT 0.00,
  `RecordedBy` int(11) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `payments`
--

CREATE TABLE `payments` (
  `PaymentID` int(11) NOT NULL,
  `BillID` int(11) NOT NULL,
  `UserID` int(11) NOT NULL,
  `AmountPaid` decimal(10,2) NOT NULL,
  `PaymentMethod` varchar(30) NOT NULL DEFAULT 'Transfer',
  `SlipFile` varchar(100) NOT NULL,
  `Status` enum('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  `PaymentDate` timestamp NOT NULL DEFAULT current_timestamp(),
  `ReceivedByAdminID` int(11) DEFAULT NULL,
  `ReviewedAt` datetime DEFAULT NULL,
  `TransRef` varchar(100) DEFAULT NULL,
  `CheckNote` varchar(255) DEFAULT NULL,
  `CheckedAt` datetime DEFAULT NULL,
  `CheckRetry` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `push_subscriptions`
--

CREATE TABLE `push_subscriptions` (
  `SubscriptionID` int(11) NOT NULL,
  `EndpointHash` char(64) NOT NULL,
  `Endpoint` varchar(1000) NOT NULL,
  `P256dh` varchar(100) NOT NULL,
  `Auth` varchar(40) NOT NULL,
  `Role` enum('Tenant','Admin') NOT NULL,
  `OwnerID` int(11) NOT NULL,
  `LoginKey` varchar(24) NOT NULL DEFAULT '',
  `PassStamp` char(16) NOT NULL,
  `CreatedAt` datetime NOT NULL DEFAULT current_timestamp(),
  `UpdatedAt` datetime NOT NULL DEFAULT current_timestamp(),
  `LastSentAt` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `remember_tokens`
--

CREATE TABLE `remember_tokens` (
  `Selector` char(24) NOT NULL,
  `ValidatorHash` char(64) NOT NULL,
  `Role` enum('Tenant','Admin') NOT NULL,
  `OwnerID` int(11) NOT NULL,
  `PassStamp` char(16) NOT NULL,
  `CreatedAt` datetime NOT NULL DEFAULT current_timestamp(),
  `ExpiresAt` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `rental_contracts`
--

CREATE TABLE `rental_contracts` (
  `ContractID` int(11) NOT NULL,
  `UserID` int(11) NOT NULL,
  `StartDate` date NOT NULL,
  `EndDate` date NOT NULL,
  `TenantSignature` mediumtext DEFAULT NULL,
  `TenantSignedAt` datetime DEFAULT NULL,
  `SignedText` mediumtext DEFAULT NULL,
  `DraftText` mediumtext DEFAULT NULL,
  `DraftHash` char(64) DEFAULT NULL,
  `UpdatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `repair_requests`
--

CREATE TABLE `repair_requests` (
  `RepairID` int(11) NOT NULL,
  `BranchID` int(11) NOT NULL,
  `UserID` int(11) DEFAULT NULL,
  `RoomName` varchar(50) NOT NULL,
  `Category` varchar(50) NOT NULL DEFAULT 'อื่นๆ',
  `Detail` varchar(1000) NOT NULL,
  `ImageFile` varchar(100) DEFAULT NULL,
  `Status` enum('New','Doing','Done','Cancelled') NOT NULL DEFAULT 'New',
  `CreatedAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `UserID` int(11) NOT NULL,
  `Username` varchar(50) NOT NULL,
  `PasswordHash` varchar(255) NOT NULL,
  `Role` enum('Tenant') NOT NULL DEFAULT 'Tenant',
  `RoomNumber` varchar(20) DEFAULT NULL,
  `IsActive` tinyint(1) NOT NULL DEFAULT 1,
  `FirstName` varchar(50) DEFAULT NULL,
  `LastName` varchar(50) DEFAULT NULL,
  `Phone` varchar(20) DEFAULT NULL,
  `Email` varchar(100) DEFAULT NULL,
  `NationalID` varchar(20) DEFAULT NULL,
  `Address` varchar(255) DEFAULT NULL,
  `CreatedAt` datetime DEFAULT current_timestamp(),
  `AdminID` int(11) DEFAULT NULL,
  `BranchID` int(11) DEFAULT NULL,
  `AnnouncementsSeenAt` datetime DEFAULT NULL,
  `SeenDocumentID` int(11) NOT NULL DEFAULT 0,
  `MustChangePassword` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `admin`
--
ALTER TABLE `admin`
  ADD PRIMARY KEY (`AdminID`),
  ADD UNIQUE KEY `UserID` (`UserID`),
  ADD KEY `BranchID` (`BranchID`);

--
-- Indexes for table `announcements`
--
ALTER TABLE `announcements`
  ADD PRIMARY KEY (`AnnouncementID`),
  ADD KEY `idx_announcement_branch` (`BranchID`,`PublishAt`),
  ADD KEY `idx_announcement_user` (`UserID`);

--
-- Indexes for table `bills`
--
ALTER TABLE `bills`
  ADD PRIMARY KEY (`BillID`),
  ADD KEY `idx_bill_user` (`UserID`);

--
-- Indexes for table `branches`
--
ALTER TABLE `branches`
  ADD PRIMARY KEY (`BranchID`);

--
-- Indexes for table `documents`
--
ALTER TABLE `documents`
  ADD PRIMARY KEY (`DocumentID`),
  ADD KEY `idx_document_user` (`UserID`);

--
-- Indexes for table `meter_readings`
--
ALTER TABLE `meter_readings`
  ADD PRIMARY KEY (`ReadingID`),
  ADD KEY `idx_meter_user` (`UserID`);

--
-- Indexes for table `payments`
--
ALTER TABLE `payments`
  ADD PRIMARY KEY (`PaymentID`),
  ADD KEY `idx_payment_user` (`UserID`),
  ADD KEY `fk_payment_bill` (`BillID`),
  ADD KEY `idx_payment_transref` (`TransRef`);

--
-- Indexes for table `push_subscriptions`
--
ALTER TABLE `push_subscriptions`
  ADD PRIMARY KEY (`SubscriptionID`),
  ADD UNIQUE KEY `uq_push_endpoint` (`EndpointHash`),
  ADD KEY `idx_push_owner` (`Role`,`OwnerID`),
  ADD KEY `idx_push_login` (`LoginKey`);

--
-- Indexes for table `remember_tokens`
--
ALTER TABLE `remember_tokens`
  ADD PRIMARY KEY (`Selector`),
  ADD KEY `idx_remember_owner` (`Role`,`OwnerID`);

--
-- Indexes for table `rental_contracts`
--
ALTER TABLE `rental_contracts`
  ADD PRIMARY KEY (`ContractID`),
  ADD UNIQUE KEY `uq_contract_user` (`UserID`);

--
-- Indexes for table `repair_requests`
--
ALTER TABLE `repair_requests`
  ADD PRIMARY KEY (`RepairID`),
  ADD KEY `idx_repair_branch` (`BranchID`,`Status`),
  ADD KEY `idx_repair_user` (`UserID`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`UserID`),
  ADD UNIQUE KEY `Username` (`Username`),
  ADD KEY `AdminID` (`AdminID`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `admin`
--
ALTER TABLE `admin`
  MODIFY `AdminID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `announcements`
--
ALTER TABLE `announcements`
  MODIFY `AnnouncementID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `bills`
--
ALTER TABLE `bills`
  MODIFY `BillID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `branches`
--
ALTER TABLE `branches`
  MODIFY `BranchID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `documents`
--
ALTER TABLE `documents`
  MODIFY `DocumentID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `meter_readings`
--
ALTER TABLE `meter_readings`
  MODIFY `ReadingID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `payments`
--
ALTER TABLE `payments`
  MODIFY `PaymentID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `push_subscriptions`
--
ALTER TABLE `push_subscriptions`
  MODIFY `SubscriptionID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `rental_contracts`
--
ALTER TABLE `rental_contracts`
  MODIFY `ContractID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `repair_requests`
--
ALTER TABLE `repair_requests`
  MODIFY `RepairID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `UserID` int(11) NOT NULL AUTO_INCREMENT;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `admin`
--
ALTER TABLE `admin`
  ADD CONSTRAINT `admin_ibfk_1` FOREIGN KEY (`BranchID`) REFERENCES `branches` (`BranchID`) ON DELETE SET NULL;

--
-- Constraints for table `announcements`
--
ALTER TABLE `announcements`
  ADD CONSTRAINT `fk_announcement_branch` FOREIGN KEY (`BranchID`) REFERENCES `branches` (`BranchID`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_announcement_user` FOREIGN KEY (`UserID`) REFERENCES `users` (`UserID`) ON DELETE CASCADE;

--
-- Constraints for table `documents`
--
ALTER TABLE `documents`
  ADD CONSTRAINT `fk_document_user` FOREIGN KEY (`UserID`) REFERENCES `users` (`UserID`) ON DELETE CASCADE;

--
-- Constraints for table `payments`
--
ALTER TABLE `payments`
  ADD CONSTRAINT `fk_payment_bill` FOREIGN KEY (`BillID`) REFERENCES `bills` (`BillID`) ON DELETE CASCADE;

--
-- Constraints for table `rental_contracts`
--
ALTER TABLE `rental_contracts`
  ADD CONSTRAINT `fk_contract_user` FOREIGN KEY (`UserID`) REFERENCES `users` (`UserID`) ON DELETE CASCADE;

--
-- Constraints for table `repair_requests`
--
ALTER TABLE `repair_requests`
  ADD CONSTRAINT `fk_repair_branch` FOREIGN KEY (`BranchID`) REFERENCES `branches` (`BranchID`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_repair_user` FOREIGN KEY (`UserID`) REFERENCES `users` (`UserID`) ON DELETE SET NULL;

--
-- Constraints for table `users`
--
ALTER TABLE `users`
  ADD CONSTRAINT `users_ibfk_1` FOREIGN KEY (`AdminID`) REFERENCES `admin` (`AdminID`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
