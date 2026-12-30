/**
 * A bKash or Nagad number buyers can send to: 01 and nine more digits, however it
 * is typed (+880, spaces, dashes). The server cleans and checks it the same way.
 */
export function walletNumberOk(value) {
  const digits = String(value || '').replace(/\D+/g, '');
  return /^(88)?01\d{9}$/.test(digits);
}
