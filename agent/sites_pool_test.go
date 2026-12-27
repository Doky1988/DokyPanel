package main

import (
	"strings"
	"testing"
)

func TestSitePoolTemplateHasNextcloudFriendlyLimits(t *testing.T) {
	pool := sitePoolTemplate(SitePayload{
		ID: 1, Domain: "example.com", PHPVersion: "8.4", User: "web1", Home: "/var/www/example.com",
	}, 6)
	for _, want := range []string{
		"pm.max_children = 6",
		"pm.start_servers = 2",
		"pm.max_spare_servers = 3",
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

func TestSitePoolSmallRAMKeepsSpareServersValid(t *testing.T) {
	pool := sitePoolTemplate(SitePayload{
		ID: 2, Domain: "small.example.com", PHPVersion: "8.5", User: "web2", Home: "/var/www/small.example.com",
	}, 3)
	for _, want := range []string{
		"pm.max_children = 3",
		"pm.start_servers = 1",
		"pm.max_spare_servers = 2",
	} {
		if !strings.Contains(pool, want) {
			t.Errorf("small-RAM site pool missing %q", want)
		}
	}
}

func TestPHPFPMaxChildrenByRAM(t *testing.T) {
	cases := map[int]int{
		1024:  3,
		2048:  3,
		4096:  5,
		8192:  6,
		16384: 8,
		32768: 10,
		65536: 10,
	}
	for memMB, want := range cases {
		if got := phpMaxChildrenForRAM(memMB); got != want {
			t.Errorf("phpMaxChildrenForRAM(%d) = %d, want %d", memMB, got, want)
		}
	}
}
