import { isSafeInternalPath, isValidUrl } from '../utils/validation';

describe('security validation helpers', () => {
  it('accepts only http and https URLs', () => {
    expect(isValidUrl('https://paystack.example/checkout/abc')).toBe(true);
    expect(isValidUrl('http://localhost:5173/pay')).toBe(true);
    expect(isValidUrl('javascript:alert(1)')).toBe(false);
    expect(isValidUrl('data:text/html,<script>alert(1)</script>')).toBe(false);
  });

  it('accepts only safe internal paths', () => {
    expect(isSafeInternalPath('/student/pay')).toBe(true);
    expect(isSafeInternalPath('//evil.example/pay')).toBe(false);
    expect(isSafeInternalPath('/\\evil.example')).toBe(false);
    expect(isSafeInternalPath('https://evil.example/pay')).toBe(false);
  });
});
