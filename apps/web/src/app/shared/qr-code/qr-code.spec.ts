import { encodeQr, formatBits, numDataCodewords, qrToSvgPath, reedSolomonDivisor, reedSolomonRemainder, versionBits } from './qr-code';

describe('QR code encoder', () => {
  it('computes Reed-Solomon codewords (HELLO WORLD, version 1-M)', () => {
    const data = [32, 91, 11, 120, 209, 114, 220, 77, 67, 64, 236, 17, 236, 17, 236, 17];
    expect(reedSolomonRemainder(data, reedSolomonDivisor(10))).toEqual([196, 35, 39, 119, 235, 215, 231, 226, 93, 23]);
  });

  it('produces the ISO 18004 format and version strings', () => {
    expect(formatBits('L', 0)).toBe(0b111011111000100);
    expect(formatBits('M', 0)).toBe(0b101010000010010);
    expect(formatBits('Q', 0)).toBe(0b011010101011111);
    expect(formatBits('H', 0)).toBe(0b001011010001001);
    expect(versionBits(7)).toBe(0x07c94);
  });

  it('matches the byte-mode capacities of the standard (level M)', () => {
    const capacities = [14, 26, 42, 62, 84, 106, 122, 152, 180, 213];
    capacities.forEach((capacity, index) => {
      const version = index + 1;
      const countBits = version <= 9 ? 8 : 16;
      expect(Math.floor((numDataCodewords(version, 'M') * 8 - 4 - countBits) / 8)).toBe(capacity);
    });
  });

  it('draws the finder patterns and fits an otpauth URI in a small version', () => {
    const uri =
      'otpauth://totp/Supabase-Laravel:jane%40example.com?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP&issuer=Supabase-Laravel&algorithm=SHA1&digits=6&period=30';
    const qr = encodeQr(uri);

    expect(qr.version).toBeLessThanOrEqual(10);
    expect(qr.size).toBe(qr.version * 4 + 17);
    for (const [ox, oy] of [[0, 0], [qr.size - 7, 0], [0, qr.size - 7]]) {
      for (let y = 0; y < 7; y++) {
        for (let x = 0; x < 7; x++) {
          const ring = Math.max(Math.abs(x - 3), Math.abs(y - 3));
          expect(qr.modules[oy + y][ox + x]).toBe(ring !== 2);
        }
      }
    }
    expect(qr.modules[qr.size - 8][8]).toBeTrue(); // dark module
    expect(qrToSvgPath(qr)).toContain('M4,4h1v1h-1z');
  });

  it('refuses data longer than version 40', () => {
    expect(() => encodeQr('x'.repeat(3000), 'H')).toThrowError(RangeError);
  });
});
