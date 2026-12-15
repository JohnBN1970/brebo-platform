const assert = require('node:assert/strict');
const { build } = require('../integration/office-intake-v1');
const fixture = () => ({
  requestId: 'KK-FICTIEF-1',
  designs: [{id:1, product:'kozijn', width_mm:1500, height_mm:1400, material:'Kunststof', layout:'two', color:'antraciet', quantity:2, location:'Woonkamer'}],
  answers: {dimensions:'yes', photos:'unknown', combined:null, flexible:'no', clear:'yes'},
  situation:'Bestaande woning', notes:'Fictief'
});
const envelope = build(fixture());
assert.equal(envelope.source, 'kozijnklaar');
assert.equal(envelope.kozijnklaar_details.designs[0].width_mm, 1500);
assert.equal(envelope.kozijnklaar_details.benefit.answers.combined, null);
assert.equal(JSON.stringify(envelope).includes('price'), false);
assert.equal(JSON.stringify(envelope).includes('email'), false);
for (const mutate of [
  x => { x.designs[0].width_mm = 399; },
  x => { x.designs[0].quantity = 101; },
  x => { x.designs.push({...x.designs[0]}); },
  x => { x.answers.clear = 'maybe'; },
  x => { x.notes = '\u0001'; },
  x => { x.requestId = 'invalid'; }
]) {
  const x = fixture(); mutate(x);
  assert.throws(() => build(x));
}
console.log('Office fictitious intake v1 envelope checks passed');
