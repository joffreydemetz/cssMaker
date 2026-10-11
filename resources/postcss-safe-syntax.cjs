// A postcss syntax for postcss-cli's --syntax option: postcss-safe-parser to read, postcss to write.
//
// postcss-cli 11 loads --parser / --syntax with a dynamic import(), which hands a CommonJS parser
// (postcss-safe-parser exports a bare function) over as a module object: `--parser
// postcss-safe-parser` fails with "parser is not a function". A syntax is an object with parse()
// and stringify(), which import() exposes as named exports of this file.
//
// Both modules are resolved from where postcss-cli itself runs (process.argv[1]), so a local
// install (node_modules/.bin) and a global one (npm -g) find the same plugins postcss-cli finds.
'use strict';

const path = require('path');

const from = [path.dirname(process.argv[1] || __filename), process.cwd(), __dirname];
const load = (name) => require(require.resolve(name, { paths: from }));

const parse = load('postcss-safe-parser');
const stringify = load('postcss').stringify;

module.exports = { parse, stringify };
