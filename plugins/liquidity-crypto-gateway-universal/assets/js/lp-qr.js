/**
 * Compact Pure-JS ISO/IEC 18004 QR Code SVG Generator (Zero External Dependencies)
 * Used in WordPress Control Plane for instant scannable APK Multi-Site Pairing & Crypto Wallets.
 * Exposed globally as window.MedCoreQR.toSvg(text, sizePx)
 */
(function(global) {
    'use strict';

    // Byte-mode QR Code encoder (Versions 1..12, ECC Level M)
    var EXP = new Array(256), LOG = new Array(256);
    for (var i = 0, x = 1; i < 256; i++) {
        EXP[i] = x;
        if (i < 255) LOG[x] = i;
        x = (x << 1) ^ (x & 0x80 ? 0x11d : 0);
    }
    function gfMul(a, b) {
        return (a === 0 || b === 0) ? 0 : EXP[(LOG[a] + LOG[b]) % 255];
    }
    function rsDivisor(degree) {
        var res = new Array(degree).fill(0);
        res[degree - 1] = 1;
        var root = 1;
        for (var i = 0; i < degree; i++) {
            for (var j = 0; j < degree; j++) {
                res[j] = gfMul(res[j], root) ^ (j + 1 < degree ? res[j + 1] : 0);
            }
            root = gfMul(root, 2);
        }
        return res;
    }
    function rsRemainder(data, divisor) {
        var deg = divisor.length;
        var rem = new Array(deg).fill(0);
        for (var i = 0; i < data.length; i++) {
            var factor = data[i] ^ rem.shift();
            rem.push(0);
            for (var j = 0; j < deg; j++) rem[j] ^= gfMul(divisor[j], factor);
        }
        return rem;
    }

    // Table of Version -> [totalCodewords, ecPerBlock, blocksG1, dataPerBlockG1, blocksG2, dataPerBlockG2, alignPos[]] for ECC M
    var VERSIONS_M = {
        1:  [26,  10, 1, 16, 0, 0, []],
        2:  [44,  16, 1, 28, 0, 0, [6,18]],
        3:  [70,  26, 1, 44, 0, 0, [6,22]],
        4:  [100, 18, 2, 32, 0, 0, [6,26]],
        5:  [134, 24, 2, 43, 0, 0, [6,30]],
        6:  [172, 16, 4, 27, 0, 0, [6,34]],
        7:  [196, 18, 4, 31, 0, 0, [6,22,38]],
        8:  [242, 22, 2, 38, 2, 39, [6,24,42]],
        9:  [292, 22, 3, 36, 2, 37, [6,26,46]],
        10: [346, 26, 4, 43, 1, 44, [6,28,50]],
        11: [404, 30, 1, 50, 4, 51, [6,30,54]],
        12: [466, 22, 6, 36, 2, 37, [6,32,58]]
    };

    function encodeUtf8(str) {
        if (typeof TextEncoder !== 'undefined') {
            return Array.from(new TextEncoder().encode(str));
        }
        var out = [];
        for (var i = 0; i < str.length; i++) out.push(str.charCodeAt(i) & 0xff);
        return out;
    }

    function encodeQR(text) {
        var bytes = encodeUtf8(String(text || ''));
        var ver = 0;
        for (var v = 1; v <= 12; v++) {
            var spec = VERSIONS_M[v];
            var capBytes = spec[2] * spec[3] + spec[4] * spec[5];
            var headerBits = 4 + (v >= 10 ? 16 : 8);
            if (headerBits + bytes.length * 8 <= capBytes * 8) {
                ver = v;
                break;
            }
        }
        if (!ver) return null;

        var spec = VERSIONS_M[ver];
        var totalDataCw = spec[2] * spec[3] + spec[4] * spec[5];
        var bits = [];
        function pushBits(val, len) {
            for (var b = len - 1; b >= 0; b--) bits.push((val >>> b) & 1);
        }
        pushBits(4, 4); // Byte mode
        pushBits(bytes.length, ver >= 10 ? 16 : 8);
        for (var i = 0; i < bytes.length; i++) pushBits(bytes[i], 8);
        for (var t = 0; t < 4 && bits.length < totalDataCw * 8; t++) bits.push(0);
        while (bits.length % 8 !== 0) bits.push(0);
        var pad = [0xec, 0x11], pi = 0;
        while (bits.length < totalDataCw * 8) { pushBits(pad[pi % 2], 8); pi++; }

        var dataCw = [];
        for (var i = 0; i < bits.length; i += 8) {
            var b = 0;
            for (var k = 0; k < 8; k++) b = (b << 1) | bits[i + k];
            dataCw.push(b);
        }

        // Split blocks & compute RS ECC
        var blocks = [], eccBlocks = [], divisor = rsDivisor(spec[1]), off = 0;
        for (var b = 0; b < spec[2]; b++) {
            var blk = dataCw.slice(off, off + spec[3]); off += spec[3];
            blocks.push(blk); eccBlocks.push(rsRemainder(blk, divisor));
        }
        for (var b = 0; b < spec[4]; b++) {
            var blk = dataCw.slice(off, off + spec[5]); off += spec[5];
            blocks.push(blk); eccBlocks.push(rsRemainder(blk, divisor));
        }
        var codewords = [];
        var maxD = Math.max(spec[3], spec[5]);
        for (var i = 0; i < maxD; i++) {
            for (var b = 0; b < blocks.length; b++) if (i < blocks[b].length) codewords.push(blocks[b][i]);
        }
        for (var i = 0; i < spec[1]; i++) {
            for (var b = 0; b < eccBlocks.length; b++) codewords.push(eccBlocks[b][i]);
        }

        var size = ver * 4 + 17;
        var mod = [], isFunc = [];
        for (var y = 0; y < size; y++) { mod.push(new Array(size).fill(false)); isFunc.push(new Array(size).fill(false)); }

        function setFunc(x, y, v) { if (x >= 0 && y >= 0 && x < size && y < size) { mod[y][x] = v; isFunc[y][x] = true; } }
        function drawFinder(cx, cy) {
            for (var dy = -4; dy <= 4; dy++) for (var dx = -4; dx <= 4; dx++) {
                var d = Math.max(Math.abs(dx), Math.abs(dy));
                setFunc(cx + dx, cy + dy, d !== 2 && d !== 4);
            }
        }
        function drawAlign(cx, cy) {
            for (var dy = -2; dy <= 2; dy++) for (var dx = -2; dx <= 2; dx++) {
                setFunc(cx + dx, cy + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1);
            }
        }
        drawFinder(3, 3); drawFinder(size - 4, 3); drawFinder(3, size - 4);
        var ap = spec[6];
        for (var i = 0; i < ap.length; i++) for (var j = 0; j < ap.length; j++) {
            if ((i === 0 && j === 0) || (i === 0 && j === ap.length - 1) || (i === ap.length - 1 && j === 0)) continue;
            drawAlign(ap[i], ap[j]);
        }
        for (var i = 8; i < size - 8; i++) { setFunc(6, i, i % 2 === 0); setFunc(i, 6, i % 2 === 0); }
        setFunc(8, size - 8, true);

        // Reserve format bits
        for (var i = 0; i < 15; i++) {
            if (i < 6) { isFunc[8][i] = true; isFunc[i][8] = true; }
            else if (i < 8) { isFunc[8][i + 1] = true; isFunc[i + 1][8] = true; }
            else { isFunc[size - 15 + i][8] = true; isFunc[8][size - 15 + i] = true; }
        }
        if (ver >= 7) {
            for (var i = 0; i < 18; i++) {
                var a = Math.floor(i / 3), b = size - 11 + (i % 3);
                var vbit = false;
                // Compute 18-bit BCH version info
                var rem = ver;
                for (var k = 0; k < 12; k++) rem = (rem << 1) ^ ((rem >>> 11) * 0x1f25);
                var vbits = (ver << 12) | rem;
                vbit = ((vbits >>> i) & 1) !== 0;
                setFunc(b, a, vbit); setFunc(a, b, vbit);
            }
        }

        // Place data bits (mask 0: (x + y) % 2 === 0)
        var cwIdx = 0, bitIdx = 7;
        for (var right = size - 1; right >= 1; right -= 2) {
            if (right === 6) right = 5;
            for (var vert = 0; vert < size; vert++) {
                for (var j = 0; j < 2; j++) {
                    var x = right - j;
                    var upward = ((right + 1) & 2) === 0;
                    var y = upward ? size - 1 - vert : vert;
                    if (!isFunc[y][x]) {
                        var bit = false;
                        if (cwIdx < codewords.length) {
                            bit = ((codewords[cwIdx] >>> bitIdx) & 1) !== 0;
                            bitIdx--;
                            if (bitIdx < 0) { cwIdx++; bitIdx = 7; }
                        }
                        if ((x + y) % 2 === 0) bit = !bit;
                        mod[y][x] = bit;
                    }
                }
            }
        }

        // Write Format Bits (ECC M = 0b00, mask = 0 -> data = 0)
        var fmtData = (0 << 3) | 0; // ECC M + mask 0
        var rem = fmtData;
        for (var i = 0; i < 10; i++) rem = (rem << 1) ^ ((rem >>> 9) * 0x537);
        var fmt = ((fmtData << 10) | rem) ^ 0x5412;
        for (var i = 0; i < 15; i++) {
            var bit = ((fmt >>> i) & 1) !== 0;
            if (i < 6) mod[8][i] = bit; else if (i < 8) mod[8][i + 1] = bit; else mod[8][size - 15 + i] = bit;
            if (i < 8) mod[size - 1 - i][8] = bit; else if (i < 9) mod[15 - i][8] = bit; else mod[14 - i][8] = bit;
        }
        mod[size - 8][8] = true;

        return mod;
    }

    global.MedCoreQR = {
        toSvg: function(text, sizePx) {
            var mod = encodeQR(text);
            var px = sizePx || 180;
            if (!mod) return '<div style="padding:16px;border:1px dashed #cbd5e1;font-size:12px;">QR payload too long — use Copy Pairing JSON below.</div>';
            var n = mod.length, quiet = 2, total = n + quiet * 2;
            var paths = [];
            for (var y = 0; y < n; y++) {
                for (var x = 0; x < n; x++) {
                    if (mod[y][x]) {
                        paths.push('M' + (x + quiet) + ',' + (y + quiet) + 'h1v1h-1z');
                    }
                }
            }
            return '<svg xmlns="http://www.w3.org/2000/svg" width="' + px + '" height="' + px + '" viewBox="0 0 ' + total + ' ' + total + '" shape-rendering="crispEdges" style="background:#ffffff;border-radius:10px;padding:4px;border:1px solid #e2e8f0;"><path d="' + paths.join('') + '" fill="#0f172a"/></svg>';
        }
    };
})(window);
