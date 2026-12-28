package main

import (
	"strings"
	"testing"
)

func TestDBSQLGrantsPhpMyAdminOnlyUserDatabases(t *testing.T) {
	apply := dbApplySQL(dbApplyReq{Name: "shop_db", User: "shop_user", Password: "StrongPass123"})
	for _, want := range []string{
		"GRANT ALL PRIVILEGES ON `shop_db`.* TO 'shop_user'@'localhost';",
		"GRANT ALL PRIVILEGES ON `shop_db`.* TO 'dokypanel_pma'@'localhost';",
	} {
		if !strings.Contains(apply, want) {
			t.Errorf("apply SQL missing %q:\n%s", want, apply)
		}
	}
	if strings.Contains(apply, "ON *.* TO 'dokypanel_pma'") {
		t.Errorf("apply SQL must not grant global privileges to phpMyAdmin:\n%s", apply)
	}

	revoke := dbRevokePmaSQL("shop_db")
	if !strings.Contains(revoke, "REVOKE ALL PRIVILEGES ON `shop_db`.* FROM 'dokypanel_pma'@'localhost';") {
		t.Errorf("revoke SQL wrong:\n%s", revoke)
	}
	if strings.Contains(revoke, "*.*") {
		t.Errorf("revoke SQL must be scoped to a single database:\n%s", revoke)
	}

	del := dbDeleteSQL(dbDeleteReq{Name: "shop_db", User: "shop_user"})
	if !strings.Contains(del, "DROP DATABASE IF EXISTS `shop_db`;") {
		t.Errorf("delete SQL wrong:\n%s", del)
	}
}
