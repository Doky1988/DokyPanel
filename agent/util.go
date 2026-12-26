package main

import (
	"os/user"
	"strconv"
	"time"
)

func nowRFC3339() string {
	return time.Now().Format(time.RFC3339)
}

func lookupGroupGID(name string) (int, error) {
	g, err := user.LookupGroup(name)
	if err != nil {
		return 0, err
	}
	return strconv.Atoi(g.Gid)
}
