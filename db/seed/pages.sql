-- TPF Workbench seed: table `pages`. One statement, one row per line, ids fixed.
INSERT INTO `pages` (`id`, `keyword`, `url`, `id_parent_page`, `is_headless`, `nav_position`, `footer_position`, `id_page_types`, `id_page_access_types`, `is_open_access`, `is_system`, `id_published_page_versions`) VALUES
(1, 'login', '/login', NULL, 1, NULL, NULL, 2, 64, 1, 1, NULL),
(2, 'home', '/home', NULL, 0, NULL, NULL, 2, 64, 1, 1, NULL),
(6, 'missing', '/missing', NULL, 0, NULL, NULL, 2, 64, 1, 1, NULL),
(7, 'no_access', '/no-access', NULL, 0, NULL, NULL, 2, 64, 1, 1, NULL),
(8, 'no_access_guest', '/no-access-guest', NULL, 0, NULL, NULL, 2, 64, 1, 1, NULL),
(30, 'agb', '/agb', NULL, 0, NULL, 300, 2, 64, 1, 1, NULL),
(31, 'impressum', '/impressum', NULL, 0, NULL, 100, 2, 64, 1, 1, NULL),
(32, 'disclaimer', '/disclaimer', NULL, 0, NULL, 200, 2, 64, 1, 1, NULL),
(33, 'validate', '/validate/{user_id}/{token}', NULL, 0, NULL, NULL, 2, 64, 1, 1, NULL),
(35, 'reset_password', '/reset', NULL, 0, NULL, NULL, 2, 64, 1, 1, NULL),
(84, 'two-factor-authentication', '/two-factor-authentication', NULL, 1, NULL, NULL, 2, 64, 1, 1, NULL),
(85, 'tpfwb-global-css', NULL, NULL, 0, NULL, NULL, 10, 63, 0, 0, NULL),
(86, 'tpfwb-global-values', NULL, NULL, 0, NULL, NULL, 6, 64, 0, 0, NULL),
(87, 'tpfwb-cms-preferences', NULL, NULL, 0, NULL, NULL, 12, 63, 0, 0, NULL);
