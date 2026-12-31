/* global __dirname */
// B330 (2026-12-31): react-native-webview gives Android's download manager only the cookies of the site's root
// address (getCookie("https://host")). On a site in a subfolder (the test server's /ContactFoot: its sign-in cookie
// has path=/ContactFoot) a file behind the sign-in, such as a PDF in Messages, is then fetched signed out and the
// server answers 404 ("Download unsuccessful"). This asks for the cookies of the file's own address instead.
// Runs after every install: "postinstall" here, and "eas-build-post-install" on Expo's build servers.
const fs = require('fs');
const path = require('path');

const BEFORE = 'CookieManager.getInstance().getCookie(baseUrl)';
const AFTER = 'CookieManager.getInstance().getCookie(url)';

let file;
try {
  const root = path.dirname(require.resolve('react-native-webview/package.json', { paths: [path.join(__dirname, '..')] }));
  file = path.join(root, 'android', 'src', 'main', 'java', 'com', 'reactnativecommunity', 'webview', 'RNCWebViewManagerImpl.kt');
} catch {
  console.log('patch-webview-cookies: react-native-webview is not installed, nothing to do');
  process.exit(0);
}

const source = fs.readFileSync(file, 'utf8');
if (source.includes(AFTER) && !source.includes(BEFORE)) {
  console.log('patch-webview-cookies: already done');
} else if (source.includes(BEFORE)) {
  fs.writeFileSync(file, source.replace(BEFORE, AFTER));
  console.log('patch-webview-cookies: done (download cookies for the file\'s own address)');
} else {
  // Fail the install (and the APK build) rather than ship an app whose message files cannot be downloaded.
  console.error('patch-webview-cookies: the line to change was not found in ' + file + ' (react-native-webview changed?)');
  process.exit(1);
}
