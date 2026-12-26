/*
 * Writes the receipt of an offline sale with the same HTML as Views/sales/receipt_default.php and receipt_short.php,
 * so that the shop's own style sheets make it look the same. tests/JavaScript/offlineReceipt.test.cjs compares it with
 * receipts written by those views; OfflineReceiptsTest fails when a view changes. Change this file along with them.
 */
(function (window) {
    'use strict';

    const FIXED = 1;
    const ENTITIES = {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'};
    const BARS = ('212222222122222221121223121322131222122213122312132212221213221312231212112232122132122231113222123122123221223211221132'
        + '221231213212223112312131311222321122321221312212322112322211212123212321232121111323131123131321112313132113132311211313'
        + '231113231311112133112331132131113123113321133121313121211331231131213113213311213131311123311321331121312113312311332111'
        + '314111221411431111111224111422121124121421141122141221112214112412122114122411142112142211241211221114413111241112134111'
        + '111242121142121241114212124112124211411212421112421211212141214121412121111143111341131141114113114311411113411311113141'
        + '114131311141411131211412211214211232233111200000').match(/.{6}/g);

    const escape = (text) => String(text ?? '').replace(/[&<>"']/g, (letter) => ENTITIES[letter]);
    const lines = (text) => escape(text).replace(/\r\n|\n|\r/g, '<br>$&');
    const upperFirst = (text) => text.replace(/^[a-z]/, (letter) => letter.toUpperCase());

    // Code 128 the way the barcode library of the server writes it: four or more digits in a row are stored as pairs.
    function barcode(text) {
        const parts = [];
        let end = 0;
        for (const match of text.matchAll(/\d{4,}/g)) {
            const start = match.index + match[0].length % 2;
            if (start > end) {
                parts.push(['B', text.slice(end, start)]);
            }
            end = match.index + match[0].length;
            parts.push(['C', text.slice(start, end)]);
        }
        if (end < text.length) {
            parts.push(['B', text.slice(end)]);
        }
        const codes = [];
        parts.forEach(([set, content], index) => {
            codes.push(set === 'C' ? (index ? 99 : 105) : (index ? 100 : 104));
            codes.push(...(set === 'C' ? content.match(/../g).map(Number) : Array.from(content, (letter) => letter.charCodeAt(0) - 32)));
        });
        const check = codes.reduce((sum, code, index) => sum + code * Math.max(index, 1), 0) % 103;
        let left = 0;
        let bars = '';
        [...codes, check, 106, 107].forEach((code) => {
            Array.from(BARS[code], Number).forEach((size, index) => {
                if (index % 2 === 0 && size > 0) {
                    bars += '<rect x="' + left + '" y="0" width="' + size * 2 + '" height="30" />';
                }
                left += size * 2;
            });
        });
        return '<svg width="' + left + '" height="30" viewBox="0 0 ' + left + ' 30" version="1.1" xmlns="http://www.w3.org/2000/svg"><desc>' + escape(text)
            + '</desc><g id="bars" fill="black" stroke="none">' + bars + '</g></svg>';
    }

    // Sale_lib::sortAndFilterCart().
    function printed(sold, sequence) {
        const compare = (a, b) => (a < b ? -1 : Number(a > b));
        const shown = sold.filter((line) => !line.hidden).map((line) => (Number(line.price) === 0 ? {...line, discount: '0'} : line));
        return sequence === '1' || sequence === '2'
            ? shown.sort((a, b) => Number(Boolean(a.stocked)) - Number(Boolean(b.stocked)) || compare(a.description ?? '', b.description ?? '') || compare(a.name, b.name))
            : shown;
    }

    /*
     * shop is OfflinePriceList::receipt(), sale is {number, time, cashier, lines, totals, tendered, change}, and logo is
     * an address of the picture or ''.
     */
    function writeReceipt(shop, money, sale, logo) {
        const {texts, formats, show} = shop;
        const isShort = shop.template === 'receipt_short';
        const span = isShort ? 2 : 3;
        const currency = (amount) => escape(money.write(amount, formats.currency));
        const tight = 'padding-top: 4px; padding-bottom: 0;';
        const sum = (label, amount, style = '') => '<tr><td colspan="' + span + '" class="total-value"' + style + '>' + label + ':</td><td class="total-value"' + style + '>' + amount + '</td></tr>';
        let html = '<div id="receipt_wrapper" style="font-size: ' + escape(shop.font_size) + 'px;"><div id="receipt_header">';

        if (logo) {
            html += '<div id="company_name"><img id="image" src="' + escape(logo) + '" alt="company_logo"></div>';
        }
        if (show.company_name) {
            html += '<div id="company_name">' + (isShort ? escape(shop.company) : lines(shop.company)) + '</div>';
        }
        html += '<div id="company_address">' + lines(shop.address) + '</div><div id="company_phone">' + escape(shop.phone) + '</div>'
            + '<div id="sale_receipt">' + escape(texts.receipt) + '</div><div id="sale_time">' + escape(sale.time) + '</div></div>'
            + '<div id="receipt_general_info"><div id="sale_id">' + escape(texts.id + ': ' + sale.number) + '</div>'
            + '<div id="employee">' + escape(texts.employee + ': ' + sale.cashier) + '</div></div>';

        html += '<table id="receipt_items"><tr>';
        if (isShort) {
            html += '<th style="width:50%;">' + escape(texts.item_name) + '</th><th style="width:25%;">' + escape(texts.quantity) + '</th>'
                + '<th colspan="4" style="width:25%;" class="total-value">' + escape(texts.total) + '</th>';
        } else {
            html += '<th style="width: 40%;">' + escape(texts.item_name) + '</th><th style="width: 20%;">' + escape(texts.price) + '</th>'
                + '<th style="width: 20%;">' + escape(texts.quantity) + '</th><th style="width: 20%;" class="total-value">' + escape(texts.total) + '</th>'
                + (show.tax_ind ? '<th style="width: 20%;"></th>' : '');
        }
        html += '</tr>';

        printed(sale.lines, shop.line_sequence).forEach((line) => {
            const amounts = money.line(line);
            const cell = (content, name = '') => '<td' + name + ' style="' + tight + '">' + content + '</td>';
            html += '<tr class="receipt-item">' + cell(escape(upperFirst(line.name + ' ' + (line.attributes ?? ''))))
                + (isShort ? '' : cell(currency(line.price))) + cell(escape(money.write(line.quantity, formats.quantity)))
                + cell(currency(show.total_discount ? amounts.full : amounts.total), ' class="total-value"')
                + (!isShort && show.tax_ind ? cell(escape(amounts.taxed ? texts.taxed_ind : texts.nontaxed_ind)) : '') + '</tr>';

            if ((show.description && line.description) || (show.serialnumber && line.serial)) {
                html += '<tr>' + (show.description ? '<td colspan="2">' + escape(line.description) + '</td>' : '')
                    + (show.serialnumber ? '<td>' + escape(line.serial) + '</td>' : '') + '</tr>';
            }
            if (Number(line.discount) > 0) {
                html += '<tr><td colspan="' + span + '" class="discount" style="padding-top: 0;">'
                    + (Number(line.discount_type) === FIXED ? currency(line.discount) + ' ' + escape(texts.discount) : escape(money.write(line.discount, formats.percent)) + ' ' + escape(texts.discount_included))
                    + '</td><td class="total-value" style="padding-top: 0;">' + currency(amounts.total) + '</td></tr>';
            }
        });

        // A bill discount cannot be given offline, so only a shop that shows the total discount has this line.
        const discount = show.total_discount ? sale.lines.reduce((total, line) => money.add(total, money.line(line).discount), '0') : '0';
        const isDiscounted = money.compare(discount, '0') !== 0;
        if (isDiscounted || show.taxes) {
            html += sum(escape(texts.sub_total), currency(money.add(sale.totals.subtotal, discount)), ' style="padding-top: 4px;"');
        }
        if (isDiscounted) {
            html += sum(escape(texts.customer_discount), currency(money.subtract('0', discount)));
        }
        if (show.taxes) {
            sale.totals.taxes.forEach((tax) => {
                html += sum(escape(tax.label), escape(money.write(tax.amount, formats.tax)));
            });
        }

        const right = 'text-align: right;' + (show.taxes || isDiscounted ? '' : ' border-top: 2px solid black;');
        const space = isShort ? '' : '<tr><td colspan="4">&nbsp;</td></tr>';
        html += '<tr></tr><tr><td colspan="' + span + '" style="' + right + '">' + escape(texts.total) + '</td><td style="' + right + '">'
            + currency(money.compare(sale.totals.cash_total, sale.totals.total) === 0 ? sale.totals.payable : sale.totals.total) + '</td></tr>' + space;

        if (!shop.hide_cash_change && money.compare(sale.tendered, '0') !== 0) {
            html += '<tr><td colspan="' + span + '" style="text-align: right;">' + escape(texts.cash) + ' </td><td class="total-value" style="white-space: nowrap;">'
                + currency(money.subtract('0', sale.tendered)) + '</td></tr>';
        }
        html += space;
        if (!shop.hide_cash_change) {
            html += '<tr><td colspan="' + span + '" style="text-align: right;"> ' + escape(texts.change_due) + ' </td><td class="total-value">' + currency(sale.change) + '</td></tr>';
        }

        return html + '</table><div id="sale_return_policy">' + lines(shop.return_policy) + '</div>'
            + '<div id="barcode">' + barcode(sale.number) + '<br>' + escape(sale.number) + '</div></div>';
    }

    window.writeOfflineReceipt = writeReceipt;
})(window);
