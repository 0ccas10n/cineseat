-- database/migrations/2026_10_18_003_holds_bookings_concessions.down.sql
--
-- Đợt 3 — DOWN, đảo ngược. Thứ tự xoá: ngược phụ thuộc (con trước, cha sau).
-- 1. Xoá 2 FK bổ sung trên showtime_seats (BẮT BUỘC trước khi drop bảng đích)
-- 2. DROP booking_concessions → booking_items → bookings → seat_holds → concessions
-- KHÔNG xoá schema_migrations. KHÔNG tắt FK.

SET time_zone = '+00:00';

ALTER TABLE showtime_seats DROP FOREIGN KEY fk_showtime_seats_hold;
ALTER TABLE showtime_seats DROP FOREIGN KEY fk_showtime_seats_booking;

DROP TABLE IF EXISTS booking_concessions;
DROP TABLE IF EXISTS booking_items;
DROP TABLE IF EXISTS bookings;
DROP TABLE IF EXISTS seat_holds;
DROP TABLE IF EXISTS concessions;
