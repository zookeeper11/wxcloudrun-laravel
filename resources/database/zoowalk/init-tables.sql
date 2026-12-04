-- ============================================================
-- 去动物园散步才是正经事 · 完整建库建表 SQL
-- 目标数据库：dwysb
-- 适用：MySQL 5.7+ / 8.0，字符集 utf8mb4（兼容中文与 emoji）
-- 说明：本脚本可直接在 MySQL 客户端 / RDS 控制台执行。
--       所有用户数据按 client_id 隔离；目录为全局共享。
-- ============================================================

-- 1. 创建数据库（如已存在则跳过）
CREATE DATABASE IF NOT EXISTS `dwysb`
    DEFAULT CHARACTER SET utf8mb4
    DEFAULT COLLATE utf8mb4_unicode_ci;

USE `dwysb`;

-- 2. 共享菜单目录（管理员维护，全局唯一一份）
CREATE TABLE IF NOT EXISTS `zoowalk_catalog` (
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '自增主键',
    `scope_key`  VARCHAR(64)  NOT NULL COMMENT '数据集标识，默认 default',
    `payload`    LONGTEXT     NOT NULL COMMENT '完整目录 JSON（分类/场景/品类/选项/标签）',
    `updated_at` BIGINT       NOT NULL COMMENT '最后更新时间戳（毫秒）',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_catalog_scope` (`scope_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='共享菜单目录（管理员维护）';

-- 3. 用户计划草稿
CREATE TABLE IF NOT EXISTS `zoowalk_draft` (
    `client_id`  VARCHAR(64)  NOT NULL COMMENT '客户端标识',
    `payload`    LONGTEXT     NOT NULL COMMENT '草稿行数组 JSON',
    `updated_at` BIGINT       NOT NULL COMMENT '最后更新时间戳（毫秒）',
    PRIMARY KEY (`client_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='用户计划草稿';

-- 4. 用户日程
CREATE TABLE IF NOT EXISTS `zoowalk_plans` (
    `id`         VARCHAR(96)  NOT NULL COMMENT '日程 ID',
    `client_id`  VARCHAR(64)  NOT NULL COMMENT '客户端标识',
    `plan_no`    VARCHAR(32)  NOT NULL DEFAULT '' COMMENT '日程编号',
    `title`      VARCHAR(128) NOT NULL DEFAULT '' COMMENT '日程标题',
    `plan_date`  VARCHAR(16)  NOT NULL DEFAULT '' COMMENT '日程日期',
    `status`     VARCHAR(16)  NOT NULL DEFAULT 'pending' COMMENT '状态：pending/done',
    `payload`    LONGTEXT     NOT NULL COMMENT '完整日程对象 JSON',
    `created_at` BIGINT       NOT NULL COMMENT '创建时间戳（毫秒）',
    `updated_at` BIGINT       NOT NULL COMMENT '最后更新时间戳（毫秒）',
    PRIMARY KEY (`client_id`, `id`),
    KEY `idx_plans_client_date` (`client_id`, `plan_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='用户日程';

-- 5. 用户评分
CREATE TABLE IF NOT EXISTS `zoowalk_ratings` (
    `client_id`  VARCHAR(64)  NOT NULL COMMENT '客户端标识',
    `item_id`    VARCHAR(96)  NOT NULL COMMENT '菜单选项 ID',
    `plan_id`    VARCHAR(96)  NOT NULL DEFAULT '' COMMENT '所属日程 ID',
    `score`      TINYINT      NOT NULL COMMENT '评分 1-5',
    `created_at` BIGINT       NOT NULL COMMENT '创建时间戳（毫秒）',
    `updated_at` BIGINT       NOT NULL COMMENT '最后更新时间戳（毫秒）',
    PRIMARY KEY (`client_id`, `item_id`, `plan_id`),
    KEY `idx_ratings_item` (`client_id`, `item_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='用户评分';

-- 6. 用户打卡地（含推荐店铺与菜品，嵌套在一个 JSON 中）
CREATE TABLE IF NOT EXISTS `zoowalk_places` (
    `id`         VARCHAR(96)  NOT NULL COMMENT '打卡地 ID',
    `client_id`  VARCHAR(64)  NOT NULL COMMENT '客户端标识',
    `name`       VARCHAR(128) NOT NULL DEFAULT '' COMMENT '打卡地名称',
    `payload`    LONGTEXT     NOT NULL COMMENT '打卡地完整对象（含店铺/菜品）JSON',
    `created_at` BIGINT       NOT NULL COMMENT '创建时间戳（毫秒）',
    `updated_at` BIGINT       NOT NULL COMMENT '最后更新时间戳（毫秒）',
    PRIMARY KEY (`client_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='用户打卡地（含店铺与菜品）';

-- 7. 元数据（管理员列表等）
CREATE TABLE IF NOT EXISTS `zoowalk_meta` (
    `meta_key`   VARCHAR(64)  NOT NULL COMMENT '元数据键',
    `meta_value` LONGTEXT     NOT NULL COMMENT '元数据值',
    `updated_at` BIGINT       NOT NULL COMMENT '最后更新时间戳（毫秒）',
    PRIMARY KEY (`meta_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='元数据（如管理员列表）';

-- ============================================================
-- 执行完成后，可用以下命令核对：
--   SHOW TABLES;
--   SELECT COUNT(*) FROM zoowalk_catalog;
-- ============================================================
