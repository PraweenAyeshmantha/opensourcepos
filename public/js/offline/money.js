/*
 * Works out an offline sale exactly like the server does (Sale_lib, Tax_lib, OfflineSaleReader::amounts). Amounts are
 * whole numbers with a number of decimals, never floating point. tests/JavaScript/offlineMoney.test.cjs compares it
 * with carts calculated by PHP; OfflineCartsTest fails when PHP itself no longer gives those totals.
 */
(function (window) {
    'use strict';

    const FIXED = 1;
    const power = (places) => 10n ** BigInt(places);
    const absolute = (value) => (value < 0n ? -value : value);

    function parse(text) {
        const match = /^(-?)(\d+)(?:\.(\d+))?$/.exec(String(text));
        if (!match) {
            throw new Error('Not an amount: ' + text);
        }
        const decimals = match[3] ?? '';
        const value = BigInt(match[2] + decimals);
        return {value: match[1] ? -value : value, places: decimals.length};
    }

    function write(number) {
        const digits = absolute(number.value).toString().padStart(number.places + 1, '0');
        const whole = digits.slice(0, digits.length - number.places);
        const decimals = digits.slice(digits.length - number.places);
        return (number.value < 0n ? '-' : '') + whole + (decimals ? '.' + decimals : '');
    }

    // Like bcmath, everything beyond the wanted decimals is cut off, not rounded.
    function cut(number, places) {
        return number.places <= places
            ? {value: number.value * power(places - number.places), places}
            : {value: number.value / power(number.places - places), places};
    }

    function add(a, b, places) {
        const common = Math.max(a.places, b.places);
        return cut({value: cut(a, common).value + cut(b, common).value, places: common}, places);
    }

    const subtract = (a, b, places) => add(a, {value: -b.value, places: b.places}, places);
    const multiply = (a, b, places) => cut({value: a.value * b.value, places: a.places + b.places}, places);

    function divide(a, b, places) {
        return {value: (a.value * power(places + b.places)) / (b.value * power(a.places)), places};
    }

    function compare(a, b) {
        const common = Math.max(a.places, b.places);
        const left = cut(a, common).value;
        const right = cut(b, common).value;
        return left < right ? -1 : Number(left > right);
    }

    // The modes are PHP's: 1 half up, 2 half down, 3 half even, 4 half odd.
    function round(number, places, mode = 1) {
        if (number.places <= places) {
            return cut(number, places);
        }
        const unit = power(number.places - places);
        const size = absolute(number.value);
        let whole = size / unit;
        const twice = (size % unit) * 2n;
        const odd = whole % 2n === 1n;
        if (twice > unit || (twice === unit && (mode === 1 || (mode === 3 && odd) || (mode === 4 && !odd)))) {
            whole += 1n;
        }
        return {value: number.value < 0n ? -whole : whole, places};
    }

    // Rounding_mode::round_number(). Up and down use floating point on the server, so they do here as well.
    function roundCash(number, places, mode) {
        if (mode === 5 || mode === 6) {
            const step = mode === 5 ? Math.ceil : Math.floor;
            const factor = 10 ** places;
            const amount = Number(write(number));
            const rounded = (step(factor * amount) + step(factor * amount - step(factor * amount))) / factor;
            return parse(String(Number(rounded.toPrecision(14))));
        }
        if (mode === 7) {
            const fifth = round({value: number.value * 2n, places: number.places + 1}, places, 3);
            return {value: fifth.value * 5n, places};
        }
        return round(number, places, mode);
    }

    function createOfflineMoney(settings) {
        const scale = settings.scale;
        const hundred = parse('100');
        const decimals = settings.currency_decimals;

        function lineTotals(line) {
            const quantity = parse(line.quantity);
            const full = multiply(quantity, parse(line.price), scale);
            const off = parse(line.discount);
            const discount = round(Number(line.discount_type) === FIXED
                ? multiply(quantity, off, scale)
                : multiply(full, divide(off, hundred, scale), scale), decimals);
            return {full, discount, total: subtract(full, discount, scale)};
        }

        function taxOn(amount, percent) {
            if (settings.tax_included) {
                const share = divide(add(hundred, percent, scale), hundred, scale);
                return subtract(amount, divide(amount, share, scale), scale);
            }
            return round(multiply(amount, divide(percent, hundred, scale), scale), settings.tax_decimals);
        }

        /*
         * total is before cash rounding; payable is what the customer pays.
         */
        function totals(lines) {
            const groups = new Map();
            let total = parse('0');

            lines.forEach((line) => {
                const amount = lineTotals(line).total;
                total = add(total, amount, scale);
                let place = 0;
                line.taxes.forEach((tax) => {
                    const taxed = taxOn(amount, parse(tax.percent));
                    if (taxed.value === 0n) {
                        return;
                    }
                    place += 1;
                    const rate = String(Number(tax.percent));
                    const key = ('X' + rate + '% ' + tax.name).replace(/ /g, '-').replace(/[^A-Za-z0-9-]/g, '');
                    const group = groups.get(key);
                    if (group) {
                        group.amount = add(group.amount, taxed, 4);
                    } else {
                        groups.set(key, {label: rate + '% ' + tax.name, name: tax.name, place, amount: taxed});
                    }
                });
            });

            // The receipt lists taxes by their place on the item, then by name.
            const sorted = Array.from(groups.values()).sort((a, b) => a.place - b.place || (a.name < b.name ? -1 : Number(a.name > b.name)));
            const taxes = sorted.map((group) => ({
                label: group.label,
                amount: round(group.amount, settings.tax_included ? settings.tax_decimals : decimals),
            }));
            let subtotal = total;
            taxes.forEach((tax) => {
                if (settings.tax_included) {
                    subtotal = subtract(subtotal, tax.amount, scale);
                } else {
                    total = add(total, tax.amount, scale);
                }
            });
            const cash = settings.cash_rounded ? roundCash(total, settings.cash_decimals, settings.cash_rounding) : total;
            const payable = round(cash, decimals);

            return {
                subtotal: write(subtotal),
                taxes: taxes.map((tax) => ({label: tax.label, amount: write(tax.amount)})),
                total: write(total),
                cash_total: write(cash),
                payable: write(payable),
                rounding: write(subtract(payable, round(total, decimals), decimals)),
            };
        }

        function group(digits) {
            return settings.number.group === '' ? digits : digits.replace(/\B(?=(\d{3})+$)/g, settings.number.group);
        }

        function format(text, places = decimals) {
            const [whole, rest] = write(round(parse(text), places)).replace('-', '').split('.');
            return (parse(text).value < 0n ? '-' : '') + group(whole) + (rest ? settings.number.decimal + rest : '');
        }

        // Writes an amount like the server's NumberFormatter does, for the receipt. OfflinePriceList::format() made the style.
        function writeStyled(text, style) {
            const number = parse(text);
            const [whole, decimals] = write(round({value: absolute(number.value), places: number.places}, style.decimals, 3)).split('.');
            let start = whole.length > style.group_from ? whole.length - style.groups[0] : 0;
            let grouped = whole.slice(start);
            while (start > 0) {
                const next = Math.max(0, start - style.groups[1]);
                grouped = whole.slice(next, start) + style.group + grouped;
                start = next;
            }
            const digits = (grouped + (decimals ? style.decimal + decimals : '')).replace(/\d/g, (digit) => String.fromCodePoint(style.zero + Number(digit)));
            const [before, after] = number.value < 0n ? style.negative : style.positive;
            return before + digits + after;
        }

        return {
            totals,
            write: writeStyled,
            // The same item loose and in a kit is one line, like in Sale_lib::add_item(), unless it costs something else.
            merge(lines) {
                const same = (a, b) => a.item_id === b.item_id && Boolean(a.hidden) === Boolean(b.hidden) && Number(a.discount_type) === Number(b.discount_type)
                    && compare(parse(a.price), parse(b.price)) === 0 && compare(parse(a.discount), parse(b.discount)) === 0;
                const isPlain = (line) => !line.single && !line.separate && line.barcode === undefined;
                return lines.reduce((merged, line) => {
                    const other = isPlain(line) ? merged.find((earlier) => isPlain(earlier) && same(earlier, line)) : undefined;
                    if (other) {
                        other.quantity = write(add(parse(other.quantity), parse(line.quantity), Math.max(scale, 3)));
                    } else {
                        merged.push({...line});
                    }
                    return merged;
                }, []);
            },
            // What the receipt says about one line.
            line(line) {
                const amounts = lineTotals(line);
                return {
                    full: write(amounts.full), discount: write(amounts.discount), total: write(amounts.total),
                    taxed: line.taxes.some((tax) => taxOn(amounts.total, parse(tax.percent)).value !== 0n),
                };
            },
            lineTotal: (line) => write(lineTotals(line).total),
            format,
            currency: (text) => (parse(text).value < 0n ? '-' : '') + settings.number.prefix + format(text.replace('-', '')) + settings.number.suffix,
            // A weight keeps its decimals, also in a shop that writes whole quantities.
            quantity: (text) => format(text, Math.max(settings.quantity_decimals, text.replace(/^[^.]*\.?/, '').replace(/0+$/, '').length)),
            // What the cashier typed, or null when it is not a usable amount.
            read(text, places = decimals) {
                let plain = String(text).trim();
                if (settings.number.group !== '') {
                    plain = plain.split(settings.number.group).join('');
                }
                plain = plain.replace(settings.number.decimal, '.');
                if (!/^(\d{1,12}(\.\d*)?|\.\d+)$/.test(plain)) {
                    return null;
                }
                const number = parse(plain.replace(/^\./, '0.').replace(/\.$/, ''));
                return number.places > places && compare(cut(number, places), number) !== 0 ? null : write(cut(number, places));
            },
            add: (a, b) => write(add(parse(a), parse(b), Math.max(scale, 3))),
            subtract: (a, b) => write(subtract(parse(a), parse(b), Math.max(scale, 3))),
            multiply: (a, b) => write(multiply(parse(a), parse(b), Math.max(scale, 3))),
            // How many pieces an amount buys, cut off like Sale_lib::get_quantity_sold().
            pieces: (amount, price) => write(divide(parse(amount), parse(price), settings.quantity_decimals)),
            compare: (a, b) => compare(parse(a), parse(b)),
        };
    }

    /*
     * Reads a barcode that holds a weight or a price, like Token_lib::parse_barcode(): the format found closest to the
     * start of the barcode counts, then the first in the settings.
     */
    function readBarcode(barcode, formats) {
        let best = null;
        let tokens = [];
        formats.forEach((format) => {
            let match = null;
            try {
                match = new RegExp(format.pattern).exec(barcode);
            } catch (error) {
                // A format that the server cannot use either.
            }
            if (match && (best === null || match.index < best.index)) {
                best = match;
                tokens = format.tokens;
            }
        });
        const found = Object.fromEntries(tokens.map((token, index) => [token, best[index + 1]]));
        return {
            item: found.I ?? barcode,
            quantity: found.W === undefined ? '1' : write(divide(parse(found.W), parse('1000'), 3)),
            price: found.P === undefined ? null : String(BigInt(found.P)),
        };
    }

    window.createOfflineMoney = createOfflineMoney;
    window.readOfflineBarcode = readBarcode;
})(window);
