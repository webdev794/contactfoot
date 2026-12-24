// Metro (Expo's bundler): the app also bundles the shared code in ../packages/shared (code lists, translations,
// menu and helpers shared with the website), imported as "@shared/..." (tsconfig.json paths).
const path = require('path');
const { getDefaultConfig } = require('expo/metro-config');

const config = getDefaultConfig(__dirname);

config.watchFolders = [...(config.watchFolders ?? []), path.resolve(__dirname, '../packages/shared')];

module.exports = config;
