package solution

import (
	"encoding/json"
	"net/http"
	"net/url"
	"path/filepath"
)

func Response() (string, error) {
	endpoint := url.URL{Scheme: "https", Host: "example.test", Path: "/health"}
	payload, err := json.Marshal(map[string]string{
		"status": http.StatusText(http.StatusOK),
		"url":    endpoint.String(),
		"file":   filepath.Base("reports/health.json"),
	})
	return string(payload), err
}
