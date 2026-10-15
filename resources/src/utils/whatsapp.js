// Free "Send via WhatsApp" — opens a wa.me link (WhatsApp Web/Desktop or the phone app) with the
// message pre-typed. No API, no cost. Converts a local number to international form first.
//   0300-1234567  ->  923001234567   (default country code 92 = Pakistan)

export function normalizePhone(raw, cc) {
  cc = String(cc || "92");
  let p = String(raw == null ? "" : raw).replace(/[^\d+]/g, ""); // keep digits (and a leading +)
  if (p.indexOf("+") === 0) p = p.slice(1);
  if (p.indexOf("00") === 0) p = p.slice(2);       // 0092... -> 92...
  if (!p) return "";
  if (p.indexOf(cc) === 0) return p;               // already starts with the country code
  if (p.indexOf("0") === 0) return cc + p.slice(1); // local 0300... -> 92300...
  return cc + p;                                   // bare local number
}

// Returns true if it opened a link, false if the phone was missing/too short.
export function openWhatsApp(phone, message, cc) {
  const p = normalizePhone(phone, cc);
  if (!p || p.length < 10) return false;
  window.open("https://wa.me/" + p + "?text=" + encodeURIComponent(message || ""), "_blank");
  return true;
}
