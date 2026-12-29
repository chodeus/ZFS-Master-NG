// Unraid's own script that puts each inline help on its label, from the layout page of the webGUI tree under test (a file of its own since 7.2).
const fs = require('node:fs');
const path = require('node:path');

module.exports = function helpBinder(dynamix) {
  const layout = ['include/DefaultPageLayout/BodyInlineJS.php', 'include/DefaultPageLayout.php'].map(name => path.join(dynamix, name)).find(fs.existsSync);
  const source = fs.readFileSync(layout, 'utf8');
  const start = source.indexOf("$('blockquote.inline_help').each(function(i) {");
  if (start < 0) throw new Error('no help binder in ' + layout);
  let end = source.indexOf('(', start + 30), depth = 0;
  do depth += {'(': 1, ')': -1}[source[end++]] || 0; while (depth > 0);
  return source.slice(start, end) + ';';
};
