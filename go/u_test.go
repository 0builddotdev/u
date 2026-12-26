package u

import (
	"bytes"
	"encoding/json"
	"io"
	"math"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"
)

func TestVersions(t *testing.T) {
	rawVer, err := os.ReadFile("../VERSION")
	if err != nil {
		t.Fatal(err)
	}
	if want := strings.TrimSpace(string(rawVer)); Version != want {
		t.Fatalf("Version = %q, want %q", Version, want)
	}

	rawLock, err := os.ReadFile("../0build.lock.json")
	if err != nil {
		t.Fatal(err)
	}
	var lock struct {
		Version string `json:"version"`
	}
	if err := json.Unmarshal(rawLock, &lock); err != nil {
		t.Fatal(err)
	}
	if ZeroBuildVersion != lock.Version {
		t.Fatalf("ZeroBuildVersion = %q, want %q", ZeroBuildVersion, lock.Version)
	}
}

func TestConformance(t *testing.T) {
	files, err := filepath.Glob("../tests/*/*.json")
	if err != nil || len(files) == 0 {
		t.Fatalf("no conformance cases found (%v)", err)
	}
	for _, file := range files {
		rel, _ := filepath.Rel("..", file)
		t.Run(rel, func(t *testing.T) {
			raw, err := os.ReadFile(file)
			if err != nil {
				t.Fatal(err)
			}
			root, err := decodeOrderedJSON(raw)
			if err != nil {
				t.Fatal(err)
			}
			obj := root.(*OrderedMap)
			tagV, _ := obj.Get("tag")
			inV, _ := obj.Get("in")
			outV, _ := obj.Get("out")

			got := Tag(tagV.(string), inV.(*OrderedMap))
			wantMap := outV.(*OrderedMap)

			gotMap := NewMap()
			for _, a := range got {
				gotMap.Set(a.Name, a.Value)
			}

			if !equalOrderedValue(gotMap, wantMap) {
				t.Fatalf("mismatch:\n  want: %s\n  got:  %s", marshalOrdered(wantMap), marshalOrdered(gotMap))
			}
		})
	}
}

func decodeOrderedJSON(raw []byte) (any, error) {
	dec := json.NewDecoder(bytes.NewReader(raw))
	v, err := decodeValue(dec)
	if err != nil {
		return nil, err
	}
	return v, nil
}

func decodeValue(dec *json.Decoder) (any, error) {
	tok, err := dec.Token()
	if err != nil {
		return nil, err
	}
	delim, ok := tok.(json.Delim)
	if !ok {
		return tok, nil
	}
	switch delim {
	case '{':
		m := NewMap()
		for dec.More() {
			kTok, err := dec.Token()
			if err != nil {
				return nil, err
			}
			v, err := decodeValue(dec)
			if err != nil {
				return nil, err
			}
			m.Set(kTok.(string), v)
		}
		if _, err := dec.Token(); err != nil {
			return nil, err
		}
		return m, nil
	case '[':
		var list []any
		for dec.More() {
			v, err := decodeValue(dec)
			if err != nil {
				return nil, err
			}
			list = append(list, v)
		}
		if _, err := dec.Token(); err != nil {
			return nil, err
		}
		if list == nil {
			list = []any{}
		}
		return list, nil
	}
	return nil, io.ErrUnexpectedEOF
}

func equalOrderedValue(a, b any) bool {
	switch av := a.(type) {
	case *OrderedMap:
		bv, ok := b.(*OrderedMap)
		if !ok || !reflect.DeepEqual(av.keys, bv.keys) {
			return false
		}
		for _, k := range av.keys {
			if !equalOrderedValue(av.values[k], bv.values[k]) {
				return false
			}
		}
		return true
	case []any:
		bv, ok := b.([]any)
		if !ok || len(av) != len(bv) {
			return false
		}
		for i := range av {
			if !equalOrderedValue(av[i], bv[i]) {
				return false
			}
		}
		return true
	default:
		return reflect.DeepEqual(a, b)
	}
}

func marshalOrdered(m *OrderedMap) string {
	var b strings.Builder
	b.WriteByte('{')
	for i, k := range m.keys {
		if i > 0 {
			b.WriteByte(',')
		}
		kb, _ := json.Marshal(k)
		b.Write(kb)
		b.WriteByte(':')
		if sub, ok := m.values[k].(*OrderedMap); ok {
			b.WriteString(marshalOrdered(sub))
		} else {
			vb, _ := json.Marshal(m.values[k])
			b.Write(vb)
		}
	}
	b.WriteByte('}')
	return b.String()
}

func TestNumericTypes(t *testing.T) {
	m := NewMap()
	m.Set("a", float32(0.1))
	m.Set("b", float32(-0.0))
	m.Set("c", float32(math.NaN()))
	m.Set("d", math.Inf(1))
	m.Set("e", int8(-1))
	m.Set("f", int16(2))
	m.Set("g", int32(3))
	m.Set("h", int64(9007199254740993))
	m.Set("i", uint(4))
	m.Set("j", uint8(5))
	m.Set("k", uint16(6))
	m.Set("l", uint32(7))
	m.Set("m", uint64(8))
	m.Set("n", uintptr(9))

	in := NewMap()
	in.Set("data-u", m)

	got := Tag("p", in)
	if len(got) != 2 {
		t.Fatalf("got %d attrs, want 2: %+v", len(got), got)
	}
	wantClass := "a b e f g h i j k l m n"
	wantStyle := "--a: 0.1; --b: 0; --e: -1; --f: 2; --g: 3; --h: 9007199254740992; --i: 4; --j: 5; --k: 6; --l: 7; --m: 8; --n: 9;"
	if got[0].Name != "class" || got[0].Value != wantClass {
		t.Fatalf("class = %#v, want %q", got[0], wantClass)
	}
	if got[1].Name != "style" || got[1].Value != wantStyle {
		t.Fatalf("style = %#v, want %q", got[1], wantStyle)
	}
}

func TestOpacityEdgeCases(t *testing.T) {
	cases := []struct {
		raw  string
		want string
		ok   bool
	}{
		{"1.00000000000000001", "1%", true},
		{"0.9999999", "100%", true},
		{"100.00004%", "100%", true},
		{"100.00005%", "", false},
		{"999999999999999999999999", "", false},
		{"4.55925", "4.5593%", true},
		{"0.0461645", "4.6165%", true},
		{"0.2560515", "25.6052%", true},
	}
	for _, tc := range cases {
		got, ok := opacityPercent(tc.raw)
		if ok != tc.ok || got != tc.want {
			t.Errorf("opacityPercent(%q) = (%q, %v), want (%q, %v)", tc.raw, got, ok, tc.want, tc.ok)
		}
	}
}
