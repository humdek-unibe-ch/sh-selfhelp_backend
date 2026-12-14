-- TPF Workbench seed: table `groups`. One statement, one row per line, ids fixed.
INSERT INTO `groups` (`id`, `name`, `description`, `requires_2fa`) VALUES
(1, 'admin', 'full access', 0),
(2, 'therapist', 'access to home, legal, profile, experiment, manage experiment', 0),
(3, 'subject', 'access to home, legal, profile, experiment', 0);
