-- 手机号绑定与短信验证码登录
ALTER TABLE users
  ADD COLUMN phone VARCHAR(20) NULL DEFAULT NULL AFTER email,
  ADD COLUMN phone_verified_at DATETIME NULL DEFAULT NULL AFTER phone,
  ADD UNIQUE KEY uk_users_phone (phone);
