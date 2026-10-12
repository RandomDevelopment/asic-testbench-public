module.exports = {
  testDir: './tests/Browser',
  workers: 1,
  use: { baseURL: 'http://web:8000', trace: 'retain-on-failure' },
  outputDir: '/artifacts/browser',
  reporter: [['list'], ['junit', { outputFile: '/artifacts/browser-junit.xml' }]],
};
