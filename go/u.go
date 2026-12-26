// Package u compiles 0build utility shorthand (`data-u`) into `class` and
// `style`, and formats `cls` / `stl` maps into 0build web component slot
// syntax. Zero dependency on ztml or any template engine.
package u

import (
	"fmt"
	"math"
	"regexp"
	"strconv"
	"strings"
)

const (
	Version          = "0.1.0"
	ZeroBuildVersion = tableZeroBuildVersion
)

var (
	On   = []string{"data-u", "cls", "stl"}
	With = []string{"class", "style"}
)

var namedColors = map[string]string{
	"white":       "var(--color-white)",
	"black":       "var(--color-black)",
	"transparent": "transparent",
	"current":     "currentColor",
	"inherit":     "inherit",
}

var (
	reNonAlnum   = regexp.MustCompile(`[^A-Za-z0-9]+`)
	reNumeric    = regexp.MustCompile(`^-?\d*\.?\d+$`)
	rePalette    = regexp.MustCompile(`^([a-z]+)-(\d+)$`)
	reRawColor   = regexp.MustCompile(`^(?:#[0-9A-Fa-f]{3,8}|(?:[Rr][Gg][Bb]|[Hh][Ss][Ll]|[Oo][Kk][Ll][Cc][Hh]|[Oo][Kk][Ll][Aa][Bb]|[Cc][Oo][Ll][Oo][Rr]-[Mm][Ii][Xx]|[Vv][Aa][Rr])\((?:[^()]+|\([^()]*\))+\))$`)
	reOpacityVar = regexp.MustCompile(`^[Vv][Aa][Rr]\(--[A-Za-z0-9-]+\)$`)
	reOpacityNum = regexp.MustCompile(`^(\d+(?:\.\d+)?|\.\d+)(%?)$`)
	reSlotName   = regexp.MustCompile(`^[A-Za-z][A-Za-z0-9_-]*$`)
	reColonRuns  = regexp.MustCompile(`:+`)
)

// Map is a string-keyed ordered map passed to Tag.
type Map interface {
	Keys() []string
	Get(key string) (any, bool)
}

// Attr is a single output attribute in insertion order.
type Attr struct {
	Name  string
	Value any
}

// OrderedMap is a simple insertion-ordered map implementing Map.
type OrderedMap struct {
	keys   []string
	values map[string]any
}

func NewMap() *OrderedMap {
	return &OrderedMap{values: map[string]any{}}
}

func (m *OrderedMap) Set(key string, value any) {
	if m.values == nil {
		m.values = map[string]any{}
	}
	if _, ok := m.values[key]; !ok {
		m.keys = append(m.keys, key)
	}
	m.values[key] = value
}

func (m *OrderedMap) Get(key string) (any, bool) {
	v, ok := m.values[key]
	return v, ok
}

func (m *OrderedMap) Keys() []string {
	out := make([]string, len(m.keys))
	copy(out, m.keys)
	return out
}

func (m *OrderedMap) Len() int { return len(m.keys) }

// Tag rewrites start-tag attributes for a single HTML element (SPEC §1).
// Lists in attrs (for data-u, cls, and stl) must be []any, and maps must implement Map.
func Tag(tag string, attrs Map) []Attr {
	if attrs == nil {
		return nil
	}
	tagLower := asciiLower(tag)
	comp, isWC := tableComponents[tagLower]

	var classes []string
	var vars orderedVars
	if rawU, ok := attrs.Get("data-u"); ok {
		classes, vars = compileU(uTokens(rawU))
	}

	var out []Attr
	wroteClass := false
	wroteStyle := false
	for _, key := range attrs.Keys() {
		lower := asciiLower(key)
		value, _ := attrs.Get(key)
		if lower == "data-u" {
			continue
		}
		if lower == "class" {
			if len(classes) > 0 {
				var existing []string
				if s, ok := value.(string); ok {
					existing = splitWs(s)
				}
				merged := uniqueTokens(append(existing, classes...))
				out = append(out, Attr{Name: "class", Value: strings.Join(merged, " ")})
			} else {
				out = append(out, Attr{Name: "class", Value: value})
			}
			wroteClass = true
			continue
		}
		if lower == "style" {
			if len(vars.keys) > 0 {
				existing, _ := value.(string)
				out = append(out, Attr{Name: "style", Value: mergeStyles(vars, existing)})
			} else {
				out = append(out, Attr{Name: "style", Value: value})
			}
			wroteStyle = true
			continue
		}
		if (lower == "cls" || lower == "stl") && isWC {
			if value == false || value == nil {
				continue
			}
			if list, ok := value.([]any); ok {
				var formatted string
				if lower == "cls" {
					formatted = formatClsList(list)
				} else {
					formatted = formatStlList(list)
				}
				if formatted != "" {
					out = append(out, Attr{Name: lower, Value: formatted})
				}
				continue
			}
			if m, ok := value.(Map); ok {
				var formatted string
				if lower == "cls" {
					formatted = formatClsMap(m, comp.Cls)
				} else {
					formatted = formatStlMap(m, comp.Stl)
				}
				if formatted != "" {
					out = append(out, Attr{Name: lower, Value: formatted})
				}
				continue
			}
			out = append(out, Attr{Name: lower, Value: value})
			continue
		}
		out = append(out, Attr{Name: lower, Value: value})
	}

	if !wroteClass && len(classes) > 0 {
		out = append(out, Attr{Name: "class", Value: strings.Join(uniqueTokens(classes), " ")})
	}
	if !wroteStyle && len(vars.keys) > 0 {
		out = append(out, Attr{Name: "style", Value: mergeStyles(vars, "")})
	}
	return out
}

type orderedVars struct {
	keys   []string
	values map[string]string
}

func (v *orderedVars) set(key, val string) {
	if v.values == nil {
		v.values = map[string]string{}
	}
	if _, ok := v.values[key]; !ok {
		v.keys = append(v.keys, key)
	}
	v.values[key] = val
}

func uTokens(raw any) []string {
	switch v := raw.(type) {
	case string:
		return splitWs(v)
	case []any:
		var tokens []string
		for _, item := range v {
			if s, ok := item.(string); ok {
				tokens = append(tokens, splitWs(s)...)
			}
		}
		return tokens
	case Map:
		var tokens []string
		for _, k := range v.Keys() {
			val, _ := v.Get(k)
			switch ev := val.(type) {
			case bool:
				if ev {
					if tk := trimWs(k); tk != "" {
						tokens = append(tokens, splitWs(tk)...)
					}
				}
			case string:
				parts := splitWs(k)
				tv := trimWs(ev)
				if len(parts) > 0 && tv != "" {
					tokens = append(tokens, parts[:len(parts)-1]...)
					tokens = append(tokens, parts[len(parts)-1]+"="+tv)
				}
			default:
				if f, ok := numberToFloat64(val); ok {
					parts := splitWs(k)
					if len(parts) > 0 {
						tokens = append(tokens, parts[:len(parts)-1]...)
						tokens = append(tokens, parts[len(parts)-1]+"="+formatNumber(f))
					}
				}
			}
		}
		return tokens
	}
	return nil
}

func compileU(tokens []string) ([]string, orderedVars) {
	var classes []string
	var vars orderedVars

	for _, token := range tokens {
		eq := strings.IndexByte(token, '=')
		// 1. Literal braces: `=` AND (`{` or `}`) -> untouched class.
		if eq >= 0 && strings.ContainsAny(token, "{}") {
			classes = append(classes, token)
			continue
		}
		// 2. Plain token (no `=`).
		if eq < 0 {
			if strings.ContainsAny(token, ";{}") {
				continue
			}
			pre, base, post := parseKey(token)
			if mapped, ok := tableDisplay[base]; ok {
				base = mapped
			}
			classes = append(classes, pre+base+post)
			continue
		}
		// 3. Key=value token.
		key := token[:eq]
		value := token[eq+1:]
		if key == "" || value == "" || strings.ContainsRune(key, ';') || strings.ContainsRune(value, ';') {
			continue
		}
		// 4. Parse key and forced numeric prefix `*`.
		pre, base, post := parseKey(key)
		forced := strings.HasPrefix(base, "*")
		if forced {
			base = base[1:]
			if base == "" {
				continue
			}
		}
		// 5. Colors.
		lookup := strings.TrimSuffix(base, "/o")
		if tableColorBases[lookup] || lookup == "text" {
			if css, alpha, ok := parseColor(value); ok {
				prop := lookup
				if lookup == "text" {
					prop = "color"
				}
				vars.set(varName(pre+prop+post), css)
				if alpha != "" {
					cls := pre + prop + "/o" + post
					classes = append(classes, cls)
					vars.set(varName(cls), alpha)
				} else {
					classes = append(classes, pre+prop+post)
				}
				continue
			}
		}
		// 6. Replace `_` with ASCII space.
		value = strings.ReplaceAll(value, "_", " ")
		// 7. Scaled properties.
		if tableScaled[base] {
			numeric := forced || reNumeric.MatchString(value)
			if numeric {
				classes = append(classes, pre+base+post)
			} else {
				classes = append(classes, pre+"["+base+"]"+post)
			}
			varBase := base
			if mapped, ok := tableScaledVar[base]; ok {
				varBase = mapped
			}
			vars.set(varName(pre+varBase+post), value)
			continue
		}
		// 8. Passthrough.
		classes = append(classes, pre+base+post)
		vars.set(varName(pre+base+post), value)
	}
	return classes, vars
}

func parseKey(key string) (pre, base, post string) {
	if !strings.ContainsRune(key, ':') {
		return "", key, ""
	}
	// Split keeping delimiter runs (matching PHP preg_split('/(:+)/', ..., PREG_SPLIT_DELIM_CAPTURE)).
	var parts []string
	idx := reColonRuns.FindAllStringIndex(key, -1)
	cursor := 0
	for _, m := range idx {
		parts = append(parts, key[cursor:m[0]])
		parts = append(parts, key[m[0]:m[1]])
		cursor = m[1]
	}
	parts = append(parts, key[cursor:])
	if parts[0] == "" || parts[len(parts)-1] == "" {
		return "", key, ""
	}

	var dark bool
	var bp, pseudoClass, pseudoElement string
	hasBase := false

	for i := 0; i < len(parts); i += 2 {
		delim := ""
		if i > 0 {
			delim = parts[i-1]
		}
		seg := parts[i]
		if seg == "" || (delim != "" && delim != ":" && delim != "::") {
			return "", key, ""
		}

		if !hasBase {
			if seg == "dark" && delim != "::" {
				if dark {
					return "", key, ""
				}
				dark = true
				continue
			}
			if tableBreakpoints[seg] && delim != "::" {
				if bp != "" {
					return "", key, ""
				}
				bp = seg
				continue
			}
			if tablePseudoClasses[seg] && delim != "::" {
				if pseudoClass != "" {
					return "", key, ""
				}
				pseudoClass = seg
				continue
			}
			if tablePseudoElements[seg] {
				if pseudoElement != "" {
					return "", key, ""
				}
				pseudoElement = seg
				continue
			}
			if delim == "::" {
				return "", key, ""
			}
			base = seg
			hasBase = true
			continue
		}

		if delim == ":" && tablePseudoClasses[seg] {
			if pseudoClass != "" {
				return "", key, ""
			}
			pseudoClass = seg
			continue
		}
		if (delim == "::" || delim == ":") && tablePseudoElements[seg] {
			if pseudoElement != "" {
				return "", key, ""
			}
			pseudoElement = seg
			continue
		}
		return "", key, ""
	}
	if !hasBase {
		return "", key, ""
	}
	if dark {
		pre = "dark:"
	}
	if bp != "" {
		pre += bp + ":"
	}
	if pseudoClass != "" {
		post = ":" + pseudoClass
	}
	if pseudoElement != "" {
		post += "::" + pseudoElement
	}
	return pre, base, post
}

func varName(name string) string {
	return "--" + strings.Trim(reNonAlnum.ReplaceAllString(name, "-"), "-")
}

func parseColor(value string) (css, alpha string, ok bool) {
	if reRawColor.MatchString(value) {
		return strings.ReplaceAll(value, "_", " "), "", true
	}
	base := value
	if pos := strings.LastIndexByte(value, '/'); pos >= 0 {
		base = value[:pos]
		a, valid := opacityPercent(value[pos+1:])
		if !valid {
			return "", "", false
		}
		alpha = a
	}
	if named, found := namedColors[base]; found {
		return named, alpha, true
	}
	if m := rePalette.FindStringSubmatch(base); m != nil {
		n, err := strconv.Atoi(m[2])
		if err == nil && tableColors[m[1]] && tableIntensities[n] {
			return fmt.Sprintf("var(--color-%s-%d)", m[1], n), alpha, true
		}
	}
	if reRawColor.MatchString(base) {
		return strings.ReplaceAll(base, "_", " "), alpha, true
	}
	return "", "", false
}

func opacityPercent(raw string) (string, bool) {
	raw = trimWs(raw)
	if strings.HasPrefix(raw, "[") && strings.HasSuffix(raw, "]") {
		raw = trimWs(raw[1 : len(raw)-1])
	}
	if reOpacityVar.MatchString(raw) {
		return raw, true
	}
	m := reOpacityNum.FindStringSubmatch(raw)
	if m == nil {
		return "", false
	}
	intPart, fracPart, _ := strings.Cut(m[1], ".")
	intPart = strings.TrimLeft(intPart, "0")
	atMostOne := intPart == "" || (intPart == "1" && strings.Trim(fracPart, "0") == "")
	if m[2] == "" && atMostOne {
		if len(fracPart) < 2 {
			fracPart += strings.Repeat("0", 2-len(fracPart))
		}
		intPart = strings.TrimLeft(intPart+fracPart[:2], "0")
		fracPart = fracPart[2:]
	}
	if len(intPart) > 3 {
		return "", false
	}
	whole := 0
	if intPart != "" {
		var err error
		whole, err = strconv.Atoi(intPart)
		if err != nil {
			return "", false
		}
	}
	f5 := fracPart
	if len(f5) > 5 {
		f5 = f5[:5]
	} else if len(f5) < 5 {
		f5 += strings.Repeat("0", 5-len(f5))
	}
	frac4, err := strconv.Atoi(f5[:4])
	if err != nil {
		return "", false
	}
	scaled := whole*10000 + frac4
	if f5[4] >= '5' {
		scaled++
	}
	if scaled > 1000000 {
		return "", false
	}
	intOut, fracOut := scaled/10000, scaled%10000
	if fracOut == 0 {
		return strconv.Itoa(intOut) + "%", true
	}
	fracStr := strings.TrimRight(fmt.Sprintf("%04d", fracOut), "0")
	return fmt.Sprintf("%d.%s%%", intOut, fracStr), true
}

func mergeStyles(vars orderedVars, existing string) string {
	parts := make([]string, 0, len(vars.keys)+1)
	for _, k := range vars.keys {
		parts = append(parts, k+": "+vars.values[k]+";")
	}
	if user := trimWs(existing); user != "" {
		if !strings.HasSuffix(user, ";") {
			user += ";"
		}
		parts = append(parts, user)
	}
	return strings.Join(parts, " ")
}

type slotEntry struct {
	name  string
	items []string
}

func formatClsList(list []any) string {
	items := clsItems(collectListStrings(list))
	return joinEscaped(items, " ")
}

func formatStlList(list []any) string {
	items := stlItems(collectListStrings(list))
	return joinEscaped(items, `\; `)
}

func formatClsMap(m Map, defaultPart string) string {
	flat, slots := splitSlots(m)
	flatItems := clsItems(flat)
	if len(slots) == 0 {
		return joinEscaped(flatItems, " ")
	}
	var built []slotEntry
	for _, s := range slots {
		built = append(built, slotEntry{name: s.name, items: clsItems(s.items)})
	}
	return joinSlots(flatItems, built, defaultPart, " ", true)
}

func formatStlMap(m Map, defaultPart string) string {
	flat, slots := splitSlots(m)
	flatItems := stlItems(flat)
	if len(slots) == 0 {
		return joinEscaped(flatItems, `\; `)
	}
	var built []slotEntry
	for _, s := range slots {
		built = append(built, slotEntry{name: s.name, items: stlItems(s.items)})
	}
	return joinSlots(flatItems, built, defaultPart, `\; `, false)
}

func splitSlots(m Map) ([]string, []slotEntry) {
	var flat []string
	var slots []slotEntry
	for _, k := range m.Keys() {
		v, _ := m.Get(k)
		if list, ok := v.([]any); ok {
			if reSlotName.MatchString(k) {
				slots = append(slots, slotEntry{name: k, items: collectListStrings(list)})
			}
			continue
		}
		if sub, ok := v.(Map); ok {
			if reSlotName.MatchString(k) {
				slots = append(slots, slotEntry{name: k, items: collectMapKeys(sub)})
			}
			continue
		}
		if v == false || v == nil || v == "" {
			continue
		}
		flat = append(flat, k)
	}
	return flat, slots
}

func collectListStrings(list []any) []string {
	var out []string
	for _, item := range list {
		if s, ok := item.(string); ok && s != "" {
			out = append(out, s)
		}
	}
	return out
}

func collectMapKeys(m Map) []string {
	var out []string
	for _, k := range m.Keys() {
		v, _ := m.Get(k)
		if v == false || v == nil || v == "" {
			continue
		}
		out = append(out, k)
	}
	return out
}

func clsItems(raw []string) []string {
	var out []string
	seen := map[string]bool{}
	for _, s := range raw {
		for _, tok := range splitWs(s) {
			if strings.ContainsRune(tok, ';') || seen[tok] {
				continue
			}
			seen[tok] = true
			out = append(out, tok)
		}
	}
	return out
}

func stlItems(raw []string) []string {
	var out []string
	for _, s := range raw {
		for _, decl := range splitDeclarations(s) {
			if d := trimWs(decl); d != "" {
				out = append(out, d)
			}
		}
	}
	return out
}

func splitDeclarations(css string) []string {
	var out []string
	var buf strings.Builder
	depth := 0
	var quote byte
	for i := 0; i < len(css); i++ {
		c := css[i]
		if quote != 0 {
			if c == quote {
				quote = 0
			}
		} else if c == '"' || c == '\'' {
			quote = c
		} else if c == '(' {
			depth++
		} else if c == ')' && depth > 0 {
			depth--
		} else if c == ';' && depth == 0 {
			out = append(out, buf.String())
			buf.Reset()
			continue
		}
		buf.WriteByte(c)
	}
	out = append(out, buf.String())
	return out
}

func escapeOptionValue(s string) string {
	var out strings.Builder
	out.Grow(len(s))
	for i := 0; i < len(s); i++ {
		c := s[i]
		if (c == ':' || c == ';') && (i == 0 || s[i-1] != '\\') {
			out.WriteByte('\\')
		}
		out.WriteByte(c)
	}
	return out.String()
}

func joinEscaped(items []string, glue string) string {
	if len(items) == 0 {
		return ""
	}
	escaped := make([]string, len(items))
	for i, it := range items {
		escaped[i] = escapeOptionValue(it)
	}
	return strings.Join(escaped, glue)
}

func joinSlots(flatItems []string, slots []slotEntry, defaultPart, glue string, dedup bool) string {
	if len(flatItems) > 0 {
		merged := false
		for i := range slots {
			if slots[i].name == defaultPart {
				combined := append(append([]string(nil), flatItems...), slots[i].items...)
				if dedup {
					combined = uniqueTokens(combined)
				}
				slots[i].items = combined
				merged = true
				break
			}
		}
		if !merged {
			slots = append([]slotEntry{{name: defaultPart, items: flatItems}}, slots...)
		}
	}
	var segments []string
	for _, s := range slots {
		if len(s.items) > 0 {
			segments = append(segments, s.name+": "+joinEscaped(s.items, glue))
		}
	}
	return strings.Join(segments, "; ")
}

func splitWs(s string) []string {
	return strings.FieldsFunc(trimWs(s), func(r rune) bool {
		return r == ' ' || r == '\t' || r == '\n' || r == '\f' || r == '\r'
	})
}

func trimWs(s string) string {
	return strings.Trim(s, " \t\n\f\r")
}

func uniqueTokens(tokens []string) []string {
	var out []string
	seen := map[string]bool{}
	for _, tok := range tokens {
		if !seen[tok] {
			seen[tok] = true
			out = append(out, tok)
		}
	}
	return out
}

func asciiLower(s string) string {
	var b strings.Builder
	b.Grow(len(s))
	for i := 0; i < len(s); i++ {
		c := s[i]
		if 'A' <= c && c <= 'Z' {
			c += 'a' - 'A'
		}
		b.WriteByte(c)
	}
	return b.String()
}

func numberToFloat64(v any) (float64, bool) {
	switch n := v.(type) {
	case float64:
		return n, !math.IsNaN(n) && !math.IsInf(n, 0)
	case float32:
		f64 := float64(n)
		if math.IsNaN(f64) || math.IsInf(f64, 0) {
			return 0, false
		}
		f, _ := strconv.ParseFloat(strconv.FormatFloat(f64, 'g', -1, 32), 64)
		return f, true
	case int:
		return float64(n), true
	case int8:
		return float64(n), true
	case int16:
		return float64(n), true
	case int32:
		return float64(n), true
	case int64:
		return float64(n), true
	case uint:
		return float64(n), true
	case uint8:
		return float64(n), true
	case uint16:
		return float64(n), true
	case uint32:
		return float64(n), true
	case uint64:
		return float64(n), true
	case uintptr:
		return float64(n), true
	}
	return 0, false
}

func formatNumber(f float64) string {
	if f == 0 {
		return "0"
	}
	if abs := math.Abs(f); abs >= 1e-6 && abs < 1e21 {
		return strconv.FormatFloat(f, 'f', -1, 64)
	}
	mant, exp, _ := strings.Cut(strconv.FormatFloat(f, 'e', -1, 64), "e")
	return mant + "e" + exp[:1] + strings.TrimLeft(exp[1:], "0")
}
