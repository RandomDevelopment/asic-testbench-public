module.exports = {
  testDir: './tests/Browser',
  workers: 1,
  projects: [
    { name: 'onboarding', testMatch: 'onboarding.spec.cjs' },
    { name: 'application', testIgnore: 'onboarding.spec.cjs', dependencies: ['onboarding'] },
  ],
  use: { baseURL: 'http://web:8000', trace: 'retain-on-failure' },
  outputDir: '/artifacts/browser',
  reporter: [['list'], ['junit', { outputFile: '/artifacts/browser-junit.xml' }]],
};
