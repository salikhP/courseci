package solution

import (
    "net"
    "os"
    "strings"
    "testing"
    "time"
)

func TestValue(t *testing.T) {
    if Value() != 42 { t.Fatal("wrong value") }
    if os.Geteuid() != 65532 { t.Fatal("unexpected runner uid") }
    if _, err := os.Stat("/var/run/docker.sock"); !os.IsNotExist(err) { t.Fatal("Docker socket exposed") }
    if err := os.WriteFile("/etc/courseci-test", []byte("x"), 0600); err == nil { t.Fatal("root filesystem writable") }
    status, err := os.ReadFile("/proc/self/status")
    if err != nil || !strings.Contains(string(status), "NoNewPrivs:\t1") { t.Fatal("no-new-privileges missing") }
    connection, err := net.DialTimeout("tcp", "198.51.100.1:80", 100*time.Millisecond)
    if err == nil { connection.Close(); t.Fatal("network access available") }
}
