-- database/migrations/2026_10_18_002_scheduling_inventory.down.sql
--
-- Đợt 2 — Scheduling + Inventory (DOWN, đảo ngược).
-- Thứ tự xoá: ngược phụ thuộc (con trước, cha sau).
-- MySQL DDL implicit commit — từng DROP TABLE là 1 transaction.
-- KHÔNG dùng `SET FOREIGN_KEY_CHECKS=0` để "che" sai thứ tự.
-- KHÔNG xoá schema_migrations (giữ metadata, pattern đợt 1).

SET time_zone = '+00:00';

DROP TABLE IF EXISTS showtime_seats;
DROP TABLE IF EXISTS price_rules;
DROP TABLE IF EXISTS showtimes;
