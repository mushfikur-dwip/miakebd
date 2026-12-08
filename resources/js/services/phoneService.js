// Bangladeshi mobile numbers as customers actually type them: with or without
// the leading 0, with +880 pasted in front, with spaces or dashes, and very
// often in Bengali digits from a Bangla keyboard. The old keypress filter
// (appService.phoneNumber) rejected Bengali digits outright, so those
// customers could not enter a number at all.
const BENGALI_ZERO = 0x09E6;

export default {
    // "০১৭১২" -> "01712"; anything that is not a digit is left for the caller.
    toLatinDigits: function (value) {
        return String(value ?? '').replace(/[০-৯]/g, digit => String(digit.charCodeAt(0) - BENGALI_ZERO));
    },

    // What the field keeps while the customer types: digits only, so a pasted
    // "+880 1712-345678" or a stray letter never reaches the model.
    clean: function (value) {
        return this.toLatinDigits(value).replace(/[^0-9]/g, '');
    },

    // The local subscriber number the server stores: "1712345678". Same
    // normalisation as GuestStartRequest and AddressRequest, so one number is
    // one identity however it was typed.
    local: function (value) {
        let digits = this.clean(value);

        if (digits.startsWith('880')) {
            digits = digits.slice(3);
        }

        return digits.replace(/^0+/, '');
    },

    // 013-019 are the operator prefixes in use; 10 digits after the 0.
    isValid: function (value) {
        return /^1[3-9][0-9]{8}$/.test(this.local(value));
    },

    // A number as Bangladeshis read and dial it: "01709786330". The server
    // stores the local digits without the 0 ("1709786330") and the country
    // code apart ("+880"), and pages printed that, which is not a number
    // anyone here recognises. Anything that is not a Bangladeshi mobile
    // number keeps its country code in front, as before.
    display: function (phone, countryCode = '+880') {
        const raw = String(phone ?? '').trim();
        const code = this.clean(countryCode);

        if (raw === '') {
            return '';
        }

        if (code === '' || code === '880') {
            const local = this.local(raw);

            if (/^1[0-9]{9}$/.test(local)) {
                return '0' + local;
            }
        }

        return code === '' || raw.startsWith('+') || raw.startsWith('0') ? raw : '+' + code + ' ' + raw;
    },

    // The tel: target: the full international number, so it works from any
    // handset. "tel:1709786330" - what the helpline links used to dial - is
    // not a reachable number.
    dial: function (phone, countryCode = '+880') {
        const digits = this.clean(phone);
        const code = this.clean(countryCode) || '880';

        if (digits === '') {
            return '';
        }

        if (code === '880') {
            const local = this.local(digits);

            return 'tel:+880' + local;
        }

        return 'tel:+' + (digits.startsWith(code) ? digits : code + digits.replace(/^0+/, ''));
    }
}
