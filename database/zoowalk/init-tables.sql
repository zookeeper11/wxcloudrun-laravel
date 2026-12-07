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

-- 8. 用户账号（昵称 + 邀请码，身份由 openid 决定）
CREATE TABLE IF NOT EXISTS `zoowalk_users` (
    `client_id`    VARCHAR(64)  NOT NULL COMMENT '用户标识（openid 或公网 clientId）',
    `nickname`     VARCHAR(64)  NOT NULL DEFAULT '' COMMENT '昵称',
    `invite_code`  VARCHAR(16)  NOT NULL DEFAULT '' COMMENT '邀请码（6 位，全局唯一）',
    `created_at`   BIGINT       NOT NULL COMMENT '注册时间戳（毫秒）',
    `updated_at`   BIGINT       NOT NULL COMMENT '最后更新时间戳（毫秒）',
    PRIMARY KEY (`client_id`),
    UNIQUE KEY `uq_users_invite` (`invite_code`),
    KEY `idx_users_nickname` (`nickname`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='用户账号（昵称/邀请码）';

-- 9. 传音筒分组
CREATE TABLE IF NOT EXISTS `zoowalk_groups` (
    `id`         VARCHAR(96)  NOT NULL COMMENT '分组 ID',
    `owner_id`   VARCHAR(64)  NOT NULL COMMENT '组长 client_id',
    `name`       VARCHAR(64)  NOT NULL DEFAULT '' COMMENT '分组名称',
    `created_at` BIGINT       NOT NULL COMMENT '创建时间戳（毫秒）',
    `updated_at` BIGINT       NOT NULL COMMENT '最后更新时间戳（毫秒）',
    PRIMARY KEY (`id`),
    KEY `idx_groups_owner` (`owner_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='传音筒分组';

-- 10. 分组成员
CREATE TABLE IF NOT EXISTS `zoowalk_group_members` (
    `group_id`    VARCHAR(96)  NOT NULL COMMENT '分组 ID',
    `client_id`   VARCHAR(64)  NOT NULL COMMENT '成员 client_id',
    `nickname`    VARCHAR(64)  NOT NULL DEFAULT '' COMMENT '加入时昵称快照',
    `joined_at`   BIGINT       NOT NULL COMMENT '加入时间戳（毫秒）',
    PRIMARY KEY (`group_id`, `client_id`),
    KEY `idx_gm_client` (`client_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='分组成员';

-- 11. 推送的日程（传音筒）
CREATE TABLE IF NOT EXISTS `zoowalk_pushes` (
    `id`          VARCHAR(96)  NOT NULL COMMENT '推送 ID',
    `group_id`    VARCHAR(96)  NOT NULL COMMENT '目标分组 ID',
    `publisher_id` VARCHAR(64) NOT NULL COMMENT '发布者 client_id',
    `publisher_name` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '发布者昵称快照',
    `title`       VARCHAR(128) NOT NULL DEFAULT '' COMMENT '日程标题',
    `plan_date`   VARCHAR(16)  NOT NULL DEFAULT '' COMMENT '日程日期',
    `payload`     LONGTEXT     NOT NULL COMMENT '完整日程对象 JSON',
    `created_at`  BIGINT       NOT NULL COMMENT '发布时间戳（毫秒）',
    PRIMARY KEY (`id`),
    KEY `idx_pushes_group` (`group_id`, `created_at`),
    KEY `idx_pushes_publisher` (`publisher_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='传音筒推送日程';

-- 12. 成员响应状态（一人一条，含驳回原因）
CREATE TABLE IF NOT EXISTS `zoowalk_responses` (
    `push_id`     VARCHAR(96)  NOT NULL COMMENT '推送 ID',
    `client_id`   VARCHAR(64)  NOT NULL COMMENT '响应者 client_id',
    `nickname`    VARCHAR(64)  NOT NULL DEFAULT '' COMMENT '响应者昵称快照',
    `status`      VARCHAR(16)  NOT NULL DEFAULT 'unviewed' COMMENT '状态：unviewed/viewed/known/todo/rejected',
    `reason`      VARCHAR(500) NOT NULL DEFAULT '' COMMENT '驳回原因（rejected 时必填）',
    `updated_at`  BIGINT       NOT NULL COMMENT '最后更新时间戳（毫秒）',
    PRIMARY KEY (`push_id`, `client_id`),
    KEY `idx_resp_client` (`client_id`, `updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='日程响应状态';

-- 13. 常驻计划（老师课表 / 健身计划 / 吃药看病）
CREATE TABLE IF NOT EXISTS `zoowalk_routines` (
    `id`          VARCHAR(96)  NOT NULL COMMENT '计划 ID',
    `client_id`   VARCHAR(64)  NOT NULL COMMENT '所属客户端',
    `type`        VARCHAR(16)  NOT NULL DEFAULT 'class' COMMENT '类型：class/fitness/medical',
    `title`       VARCHAR(128) NOT NULL DEFAULT '' COMMENT '计划名称',
    `payload`     LONGTEXT     NOT NULL COMMENT '完整计划对象 JSON（含节次/科目/重复规则）',
    `created_at`  BIGINT       NOT NULL COMMENT '创建时间戳（毫秒）',
    `updated_at`  BIGINT       NOT NULL COMMENT '更新时间戳（毫秒）',
    PRIMARY KEY (`id`),
    KEY `idx_routines_client` (`client_id`, `type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='常驻计划模板';

-- ============================================================
-- 执行完成后，可用以下命令核对：
--   SHOW TABLES;  -- 应显示 12 张表
--   SELECT COUNT(*) FROM zoowalk_catalog;
-- ============================================================
