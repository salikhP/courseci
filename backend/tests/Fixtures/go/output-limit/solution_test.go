package solution

import ("fmt"; "strings"; "testing")

func TestValue(t *testing.T) { fmt.Print(strings.Repeat("x", 1024*1024)); t.Fatal("controlled output limit") }
