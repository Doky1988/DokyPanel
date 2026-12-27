package main

import (
	"strings"
	"testing"
)

func TestSitePoolTemplateHasNextcloudFriendlyLimits(t *testing.T) {
	pool := sitePoolTemplate(SitePayload{
		ID: 1, Domain: "example.com", PHPVersion: "8.4", User: "web1", Home: "/var/www/example.com",
	})
	for _, want := range []string{
		"php_admin_value[memory_limit] = 1G",
		"php_admin_value[upload_max_filesize] = 512M",
		"php_admin_value[post_max_size] = 550M",
		"php_admin_value[max_execution_time] = 300",
		"php_admin_value[max_input_time] = 300",
		"php_admin_value[max_input_vars] = 5000",
		"php_admin_flag[display_errors] = off",
		"php_admin_flag[expose_php] = off",
	} {
		if !strings.Contains(pool, want) {
			t.Errorf("site pool template missing %q", want)
		}
	}
	if strings.Contains(pool, "memory_limit] = 256M") {
		t.Errorf("site pool template still has the old memory_limit")
	}
}
