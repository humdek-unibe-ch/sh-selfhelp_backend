-- SPDX-FileCopyrightText: 2026 Humdek, University of Bern
-- SPDX-License-Identifier: MPL-2.0
--
-- Runs once on first MySQL container start (docker-entrypoint-initdb.d).
--
-- The MySQL image grants the `qa` user privileges only on the exact
-- MYSQL_DATABASE (`tpfwb`). The TEST suite, however, talks to the
-- `_test`-suffixed database (`tpfwb_test`, appended by the when@test
-- Doctrine config) and `app:test:reset-db` must DROP/CREATE it. A
-- wildcard grant on `tpfwb%` covers `tpfwb`, `tpfwb_test` and any
-- ParaTest `tpfwb_test<token>` shards, including CREATE/DROP DATABASE.
GRANT ALL PRIVILEGES ON `tpfwb%`.* TO 'qa'@'%';
FLUSH PRIVILEGES;
