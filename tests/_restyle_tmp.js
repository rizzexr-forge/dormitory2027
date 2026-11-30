const fs = require('fs');
const files = [
  'public/assets/js/admin.js',
  'public/assets/js/check.js',
  'public/assets/js/events.js',
  'public/assets/js/app.js',
  'public/assets/js/table.js',
  'public/assets/js/debit.js'
];
for (const f of files) {
  let s = fs.readFileSync(f, 'utf8');
  const before = s;
  s = s.split("class: 'panel hint'").join("class: 'card pad hint'");
  s = s.split("class: 'panel btn-row'").join("class: 'card pad btn-row'");
  s = s.split("class: 'panel'").join("class: 'card pad'");
  if (s !== before) {
    fs.writeFileSync(f, s);
    console.log(f + ': updated');
  } else {
    console.log(f + ': no change');
  }
}
