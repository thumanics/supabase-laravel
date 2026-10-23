// Karma configuration file, see link for more information
// https://karma-runner.github.io/1.0/config/configuration-file.html
//
// Same plugins as the defaults of the Angular CLI karma builder (no
// `karma-coverage-istanbul-reporter`, which was never installed). Coverage:
// `ng test --code-coverage` instruments the bundle through the builder and
// writes `coverageReporter` below with the `karma-coverage` plugin, to add to
// package.json the day a coverage report is wanted.
//
// CI / local one-shot run: `npm test -- --watch=false --browsers=ChromeHeadless`
// (karma-chrome-launcher reads CHROME_BIN when Chrome is not on the default path).

module.exports = function (config) {
  config.set({
    basePath: '',
    frameworks: ['jasmine', '@angular-devkit/build-angular'],
    plugins: [
      require('karma-jasmine'),
      require('karma-chrome-launcher'),
      require('karma-jasmine-html-reporter'),
      require('@angular-devkit/build-angular/plugins/karma')
    ],
    client: {
      jasmine: {
        // Specs share a TestBed teardown (src/test.ts); a stable order keeps failures reproducible.
        random: false
      },
      clearContext: false // leave Jasmine Spec Runner output visible in browser
    },
    jasmineHtmlReporter: {
      suppressAll: true // removes the duplicated traces
    },
    coverageReporter: {
      dir: require('path').join(__dirname, './coverage/web'),
      subdir: '.',
      reporters: [{ type: 'html' }, { type: 'text-summary' }]
    },
    reporters: ['progress', 'kjhtml'],
    port: 9876,
    colors: true,
    logLevel: config.LOG_INFO,
    autoWatch: true,
    browsers: ['Chrome'],
    customLaunchers: {
      ChromeHeadlessCI: {
        base: 'ChromeHeadless',
        flags: ['--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage']
      }
    },
    singleRun: false,
    restartOnFileChange: true
  });
};
