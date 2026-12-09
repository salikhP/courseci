package solution

import (
	"strings"
	"testing"
)

func TestResponse(t *testing.T) {
	response, err := Response()
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(response, `"status":"OK"`) {
		t.Fatalf("unexpected response: %s", response)
	}
}
