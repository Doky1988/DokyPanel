package main

import (
	"crypto/rand"
	"encoding/base64"
	"encoding/hex"
	"fmt"
	"html"
	"mime"
	"strings"
	"time"
)

const (
	mailBg       = "#f5f7fb"
	mailCard     = "#ffffff"
	mailBorder   = "#e6eaf2"
	mailLine     = "#eef2f7"
	mailText     = "#0f172a"
	mailNavy     = "#0b1220"
	mailMuted    = "#64748b"
	mailMuted2   = "#94a3b8"
	mailTeal     = "#14b8a6"
	mailTealDark = "#0d9488"
	mailFont     = "Inter,-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif"
	mailMono     = "ui-monospace,SFMono-Regular,Menlo,Consolas,monospace"
)

func mailEscape(s string) string { return html.EscapeString(s) }

func mailHTMLPage(preheader, title, badgeText, badgeBg, badgeFg, intro, bodyHTML, panelURL string) string {
	var b strings.Builder
	b.WriteString(`<!doctype html><html lang="hu"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light only"><meta name="supported-color-schemes" content="light"><title>`)
	b.WriteString(mailEscape(title))
	b.WriteString(`</title></head>`)
	b.WriteString(`<body style="margin:0;padding:0;background-color:` + mailBg + `;color:` + mailText + `;font-family:` + mailFont + `;">`)
	if preheader != "" {
		b.WriteString(`<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;">` + mailEscape(preheader) + `</div>`)
	}
	b.WriteString(`<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:` + mailBg + `;padding:24px 12px;"><tr><td align="center">`)
	b.WriteString(`<table role="presentation" width="600" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:600px;background-color:` + mailCard + `;border:1px solid ` + mailBorder + `;border-radius:16px;overflow:hidden;">`)
	b.WriteString(`<tr><td style="padding:22px 28px;background-color:` + mailNavy + `;background-image:linear-gradient(180deg,#0b1220 0%,#0c1526 100%);">`)
	b.WriteString(`<table role="presentation" cellspacing="0" cellpadding="0" border="0"><tr><td width="38" height="38" align="center" valign="middle" style="width:38px;height:38px;border-radius:11px;background-color:` + mailTeal + `;background-image:linear-gradient(135deg,#0f9488 0%,#14b8a6 55%,#22d3ee 100%);color:#ffffff;font-size:19px;font-weight:800;text-align:center;">D</td>`)
	b.WriteString(`<td style="padding-left:11px;"><div style="font-size:19px;font-weight:800;color:#ffffff;letter-spacing:-0.2px;line-height:1.1;">DokyPanel</div><div style="font-size:10px;font-weight:700;color:#7c8ca3;letter-spacing:0.16em;text-transform:uppercase;margin-top:4px;">Server Control</div></td></tr></table>`)
	b.WriteString(`</td></tr>`)
	b.WriteString(`<tr><td style="padding:24px 28px 6px 28px;">`)
	b.WriteString(`<div style="margin-bottom:12px;"><span style="display:inline-block;padding:5px 10px;border-radius:999px;background-color:` + badgeBg + `;color:` + badgeFg + `;font-size:12px;font-weight:700;line-height:1.2;">` + mailEscape(badgeText) + `</span></div>`)
	b.WriteString(`<h1 style="margin:0 0 8px 0;font-size:22px;line-height:1.25;color:` + mailNavy + `;font-weight:800;letter-spacing:-0.3px;">` + mailEscape(title) + `</h1>`)
	if intro != "" {
		b.WriteString(`<p style="margin:0;font-size:14px;line-height:1.6;color:` + mailMuted + `;">` + mailEscape(intro) + `</p>`)
	}
	b.WriteString(`</td></tr><tr><td style="padding:14px 28px 8px 28px;">`)
	b.WriteString(bodyHTML)
	b.WriteString(`</td></tr>`)
	if panelURL != "" {
		b.WriteString(`<tr><td style="padding:6px 28px 24px 28px;"><a href="` + mailEscape(panelURL) + `" style="display:inline-block;background-color:` + mailTealDark + `;color:#ffffff;text-decoration:none;font-size:14px;font-weight:700;padding:11px 18px;border-radius:9px;">Karbantartás megnyitása →</a></td></tr>`)
	} else {
		b.WriteString(`<tr><td style="padding:6px 28px 18px 28px;"></td></tr>`)
	}
	b.WriteString(`<tr><td style="padding:16px 28px 22px 28px;border-top:1px solid ` + mailLine + `;font-size:12px;line-height:1.55;color:` + mailMuted2 + `;">DokyPanel · Rendszerértesítés<br>Ez a levél a szerver karbantartási beállításai alapján készült.</td></tr>`)
	b.WriteString(`</table></td></tr></table></body></html>`)
	return b.String()
}

func mailSection(title, inner string) string {
	return `<div style="margin:0 0 14px 0;padding:14px 16px;border:1px solid ` + mailBorder + `;border-radius:10px;background-color:#fbfcfe;">` +
		`<div style="font-size:12px;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;color:` + mailMuted + `;margin-bottom:8px;">` + mailEscape(title) + `</div>` +
		inner + `</div>`
}

func mailInfoTable(rows [][2]string) string {
	var b strings.Builder
	b.WriteString(`<div style="margin:0 0 14px 0;padding:6px 16px;border:1px solid ` + mailBorder + `;border-radius:10px;background-color:#ffffff;"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border-collapse:collapse;">`)
	for _, row := range rows {
		b.WriteString(`<tr><td style="padding:7px 0;font-size:13px;color:` + mailMuted + `;width:38%;vertical-align:top;">` + mailEscape(row[0]) + `</td><td style="padding:7px 0;font-size:13px;color:` + mailText + `;font-weight:600;text-align:right;vertical-align:top;word-break:break-word;">` + mailEscape(row[1]) + `</td></tr>`)
	}
	b.WriteString(`</table></div>`)
	return b.String()
}

func mailParagraph(text string) string {
	return `<div style="margin:0 0 8px 0;font-size:13px;line-height:1.6;color:#334155;">` + mailEscape(text) + `</div>`
}

func mailList(items []string, mono bool, color string) string {
	if len(items) == 0 {
		return ""
	}
	font := mailFont
	if mono {
		font = mailMono
	}
	var b strings.Builder
	b.WriteString(`<div style="margin:0;">`)
	for _, item := range items {
		b.WriteString(`<div style="padding:3px 0;font-family:` + font + `;font-size:12px;line-height:1.55;color:` + color + `;word-break:break-word;">` + mailEscape(item) + `</div>`)
	}
	b.WriteString(`</div>`)
	return b.String()
}

func maintenanceMailStatus(res *MaintenanceResult) (badge, bg, fg, title, intro string) {
	healthBad := res.Health != nil && !res.Health.OK
	warn := res.OK && !healthBad && len(res.Problems) == 0
	switch {
	case !res.OK:
		return "HIBA", "#fef2f2", "#b91c1c", "A karbantartás hibával fejeződött be", "A futás közben hiba történt. Az alábbi részletek alapján ellenőrizd a rendszert."
	case !warn:
		return "Figyelmeztetés", "#fffbeb", "#b45309", "A karbantartás figyelmeztetéssel zárult", "A futás lefutott, de az ellenőrzés vagy egy művelet problémát jelzett."
	case res.RebootRequired:
		return "Újraindítás szükséges", "#fffbeb", "#b45309", "A karbantartás elkészült, de újraindítás szükséges", "A frissítések telepítve lettek. A szerver nem indul újra magától – ha megfelelő az időpont, a panelen indíthatod."
	default:
		return "Rendben", "#ecfdf5", "#047857", "A karbantartás elkészült", "Minden szükséges művelet és ellenőrzés sikeresen lefutott."
	}
}

func buildMaintenanceHTML(res *MaintenanceResult, panelURL string) string {
	badge, badgeBg, badgeFg, title, intro := maintenanceMailStatus(res)
	trigger := "Automatikus"
	if res.Trigger == "manual" {
		trigger = "Kézi indítás"
	}
	result := "Rendben"
	if !res.OK {
		result = "HIBA"
	} else if res.Health != nil && !res.Health.OK || len(res.Problems) > 0 {
		result = "Figyelmeztetés"
	}
	rows := [][2]string{
		{"Időpont", formatHuTime(res.Finished, res.Started)},
		{"Indítás", trigger},
		{"Eredmény", result},
	}
	if res.DurationSec > 0 {
		rows = append(rows, [2]string{"Futásidő", fmt.Sprintf("%d mp", res.DurationSec)})
	}
	if res.BackupID != "" {
		rows = append(rows, [2]string{"Biztonsági mentés", res.BackupID})
	}
	var body strings.Builder
	body.WriteString(mailInfoTable(rows))

	if res.Error != "" {
		body.WriteString(mailSection("Hiba", `<div style="font-size:13px;line-height:1.6;color:#b91c1c;word-break:break-word;">`+mailEscape(res.Error)+`</div>`))
	}
	if res.UpgradedCount > 0 {
		var inner strings.Builder
		items := res.Upgraded
		if len(items) > 40 {
			items = items[:40]
		}
		inner.WriteString(mailList(items, true, "#334155"))
		if len(res.Upgraded) > 40 {
			inner.WriteString(mailParagraph(fmt.Sprintf("… és további %d csomag", len(res.Upgraded)-40)))
		}
		if res.AddedCount > 0 {
			inner.WriteString(mailParagraph(fmt.Sprintf("+ %d új csomag telepítve", res.AddedCount)))
		}
		body.WriteString(mailSection(fmt.Sprintf("Frissített csomagok (%d)", res.UpgradedCount), inner.String()))
	}
	if res.PMA != nil && (res.PMA.Changed || res.PMA.Error != "") {
		var text string
		switch {
		case res.PMA.Error != "" && res.PMA.RolledBack:
			text = fmt.Sprintf("A frissítés sikertelen, a korábbi verzió (%s) visszaállítva – %s", res.PMA.Previous, res.PMA.Error)
		case res.PMA.Error != "":
			text = "A frissítés sikertelen – " + res.PMA.Error
		default:
			text = fmt.Sprintf("%s → %s", res.PMA.Previous, res.PMA.Installed)
		}
		body.WriteString(mailSection("phpMyAdmin", mailParagraph(text)))
	}
	if res.RC != nil && (res.RC.Changed || res.RC.Error != "") {
		var text string
		switch {
		case res.RC.Error != "" && res.RC.RolledBack:
			text = fmt.Sprintf("A frissítés sikertelen, a korábbi verzió (%s) visszaállítva – %s", res.RC.Previous, res.RC.Error)
		case res.RC.Error != "":
			text = "A frissítés sikertelen – " + res.RC.Error
		default:
			text = fmt.Sprintf("%s → %s", res.RC.Previous, res.RC.Installed)
		}
		body.WriteString(mailSection("Roundcube", mailParagraph(text)))
	}
	if res.Health != nil {
		var inner strings.Builder
		if res.Health.OK {
			inner.WriteString(`<div style="font-size:13px;line-height:1.6;color:#047857;font-weight:600;">Rendben · ` + fmt.Sprintf("%d/%d", res.Health.ServicesActive, res.Health.ServicesTotal) + ` szolgáltatás aktív</div>`)
		} else {
			inner.WriteString(`<div style="font-size:13px;line-height:1.6;color:#b91c1c;font-weight:600;">Probléma az ellenőrzés során</div>`)
			inner.WriteString(mailList(res.Health.Problems, false, "#b91c1c"))
		}
		body.WriteString(mailSection("Ellenőrzés", inner.String()))
	}
	if len(res.Problems) > 0 {
		body.WriteString(mailSection("Figyelmeztetések", mailList(res.Problems, false, "#b45309")))
	}
	if len(res.Notices) > 0 {
		body.WriteString(mailSection("Megjegyzések", mailList(res.Notices, false, mailMuted)))
	}
	if len(res.HeldBack) > 0 {
		body.WriteString(mailSection("Visszatartott csomagok (kézi figyelmet igényelnek)", mailList(res.HeldBack, true, "#92400e")))
	}
	if res.RebootRequired {
		body.WriteString(mailSection("Újraindítás szükséges", mailParagraph("A szerver nem indul újra magától. A panelen a Rendszerállapot oldalon indítható.")))
	}
	if res.BackupID != "" && (!res.OK || (res.Health != nil && !res.Health.OK)) {
		body.WriteString(mailSection("Biztonsági mentés", mailParagraph("Ha szükséges, a frissítés előtti biztonsági mentés ("+res.BackupID+") a panel Biztonsági mentés oldaláról visszaállítható.")))
	}
	if res.LogPath != "" {
		body.WriteString(mailSection("Napló a szerveren", mailList([]string{res.LogPath}, true, mailMuted)))
	}
	preheader := title
	if res.Error != "" {
		preheader += " – " + res.Error
	}
	return mailHTMLPage(preheader, title, badge, badgeBg, badgeFg, intro, body.String(), panelURL)
}

func buildMaintenanceEmailParts(res *MaintenanceResult, panelURL string) (subject, textBody, htmlBody string) {
	subject, textBody = buildMaintenanceEmail(res, panelURL)
	return subject, textBody, buildMaintenanceHTML(res, panelURL)
}

func buildTestEmailParts(panelURL string) (subject, textBody, htmlBody string) {
	sender, _ := maintenanceFromAddress()
	subject = "DokyPanel teszt e-mail"
	var tb strings.Builder
	tb.WriteString("DokyPanel teszt e-mail\n\nEz egy teszt üzenet a DokyPanel karbantartási értesítéseihez.\n")
	tb.WriteString("Ha megkaptad, az értesítések működnek: a karbantartás eredményéről (frissítések, hibák, újraindítás szükséges) ide fogsz értesítést kapni.\n")
	tb.WriteString("\nFeladó: " + sender + "\n")
	if panelURL != "" {
		tb.WriteString("Panel: " + panelURL + "\n")
	}
	body := mailInfoTable([][2]string{
		{"Feladó", sender},
		{"Küldő", "DokyPanel"},
		{"Állapot", "A levelezés beállítása működik"},
	}) +
		mailSection("Mi történik ezután?", mailParagraph("A jövőbeli karbantartási riportok (frissítések, hibák, újraindítás szükséges) erre az e-mail címre érkeznek.")) +
		mailSection("Teszt tartalom", mailParagraph("Ez egy teszt üzenet a DokyPanel karbantartási értesítéseihez. Ha megkaptad, az értesítések működnek."))
	htmlBody = mailHTMLPage("A DokyPanel teszt e-mail sikeresen megérkezett.", "A levelezés beállítása működik", "Működik", "#ecfdf5", "#047857", "Ez egy teszt üzenet a DokyPanel karbantartási értesítéseihez. Ha megkaptad, az értesítések működnek.", body, panelURL)
	return subject, tb.String(), htmlBody
}

func randomHexToken(n int) string {
	b := make([]byte, n)
	if _, err := rand.Read(b); err != nil {
		return fmt.Sprintf("%x", time.Now().UnixNano())
	}
	return hex.EncodeToString(b)
}

func mailHeaderSafe(s string) string {
	return strings.NewReplacer("\r", "", "\n", "").Replace(s)
}

func toCRLF(s string) string {
	s = strings.ReplaceAll(s, "\r\n", "\n")
	s = strings.ReplaceAll(s, "\r", "\n")
	return strings.ReplaceAll(s, "\n", "\r\n")
}

func base64Lines(s string) string {
	encoded := base64.StdEncoding.EncodeToString([]byte(s))
	var b strings.Builder
	for len(encoded) > 76 {
		b.WriteString(encoded[:76])
		b.WriteString("\r\n")
		encoded = encoded[76:]
	}
	b.WriteString(encoded)
	b.WriteString("\r\n")
	return b.String()
}

// buildMimeMessage builds a multipart/alternative (plain text + HTML) email
// with an explicit Message-ID and without Auto-Submitted.
func buildMimeMessage(from, to, subject, textBody, htmlBody string, now time.Time) string {
	from = mailHeaderSafe(from)
	to = mailHeaderSafe(to)
	subject = mailHeaderSafe(subject)
	domain := "localhost"
	if i := strings.LastIndex(from, "@"); i >= 0 && i+1 < len(from) {
		if d := strings.TrimSpace(from[i+1:]); d != "" {
			domain = d
		}
	}
	boundary := "dokypanel-" + randomHexToken(16)
	messageID := fmt.Sprintf("<%d.%s@%s>", now.UnixNano(), randomHexToken(8), domain)
	var msg strings.Builder
	fmt.Fprintf(&msg, "From: DokyPanel <%s>\r\n", from)
	fmt.Fprintf(&msg, "To: <%s>\r\n", to)
	fmt.Fprintf(&msg, "Subject: %s\r\n", mime.QEncoding.Encode("utf-8", subject))
	fmt.Fprintf(&msg, "Date: %s\r\n", now.Format(time.RFC1123Z))
	fmt.Fprintf(&msg, "Message-ID: %s\r\n", messageID)
	msg.WriteString("MIME-Version: 1.0\r\n")
	msg.WriteString("X-Auto-Response-Suppress: All\r\n")
	if htmlBody == "" {
		msg.WriteString("Content-Type: text/plain; charset=UTF-8\r\n")
		msg.WriteString("Content-Transfer-Encoding: base64\r\n\r\n")
		msg.WriteString(base64Lines(toCRLF(textBody)))
		return msg.String()
	}
	fmt.Fprintf(&msg, "Content-Type: multipart/alternative; boundary=\"%s\"\r\n\r\n", boundary)
	fmt.Fprintf(&msg, "--%s\r\n", boundary)
	msg.WriteString("Content-Type: text/plain; charset=UTF-8\r\n")
	msg.WriteString("Content-Transfer-Encoding: base64\r\n\r\n")
	msg.WriteString(base64Lines(toCRLF(textBody)))
	fmt.Fprintf(&msg, "--%s\r\n", boundary)
	msg.WriteString("Content-Type: text/html; charset=UTF-8\r\n")
	msg.WriteString("Content-Transfer-Encoding: base64\r\n\r\n")
	msg.WriteString(base64Lines(toCRLF(htmlBody)))
	fmt.Fprintf(&msg, "--%s--\r\n", boundary)
	return msg.String()
}
