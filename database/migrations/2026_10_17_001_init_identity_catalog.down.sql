-- database/migrations/2026_10_17_001_init_identity_catalog.down.sql
--
-- Đợt 1 — Identity + Catalog (DOWN, đảo ngược).
-- Thứ tự xoá: ngược phụ thuộc (con trước, cha sau).
-- MySQL DDL implicit commit — từng DROP TABLE là 1 transaction.
-- KHÔNG dùng `SET FOREIGN_KEY_CHECKS=0` để "che" sai thứ tự.

SET time_zone = '+00:00';

DROP TABLE IF EXISTS movie_genres;
DROP TABLE IF EXISTS seats;
DROP TABLE IF EXISTS user_sessions;
DROP TABLE IF EXISTS user_roles;
DROP TABLE IF EXISTS movies;
DROP TABLE IF EXISTS rooms;
DROP TABLE IF EXISTS users;
DROP TABLE IF EXISTS genres;
DROP TABLE IF EXISTS seat_types;
DROP TABLE IF EXISTS cinemas;
DROP TABLE IF EXISTS roles;
