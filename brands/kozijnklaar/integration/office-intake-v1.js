/* Kozijn Klaar -> CompanyControl: canonical fictitious intake v1.
 * No personal information, price or network transport belongs in this contract.
 * The trusted server-side transport must sign and submit this envelope.
 */
(function (root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  else root.KozijnKlaarIntakeV1 = api;
})(typeof globalThis !== 'undefined' ? globalThis : this, function () {
  'use strict';
  const answerKeys = ['dimensions', 'photos', 'combined', 'flexible', 'clear'];
  const validAnswers = [null, 'yes', 'no', 'unknown'];
  const layouts = {kozijn:['fixed','two','turn','three'],raam:['fixed','turn','two'],deur:['panel','half','glazed'],schuifpui:['slide','slide3']};
  const materials = ['Nog te bepalen','Kunststof','Aluminium','Hout'];
  const colors = ['wit','antraciet','zwart','creme'];
  function assert(ok, message) { if (!ok) throw new Error(message); }
  function intRange(value, min, max, name) {
    assert(Number.isSafeInteger(value) && value >= min && value <= max, 'Ongeldige ' + name);
    return value;
  }
  function string(value, max, name, allowNewline) {
    assert(typeof value === 'string' && Array.from(value).length <= max, 'Ongeldige ' + name);
    assert(!(/[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/u).test(value), 'Besturingsteken in ' + name);
    if (!allowNewline) assert(!(/[\r\n\t]/u).test(value), 'Ongeldige regelafbreking in ' + name);
    return value;
  }
  function build(input) {
    assert(input && typeof input === 'object', 'Aanvraag ontbreekt');
    assert(/^KK-[A-Za-z0-9_-]{1,80}$/.test(input.requestId || ''), 'Ongeldig request-ID');
    assert(Array.isArray(input.designs) && input.designs.length > 0 && input.designs.length <= 30, 'Ongeldig aantal ontwerpen');
    const ids = new Set();
    const designs = input.designs.map(d => {
      assert(d && typeof d === 'object', 'Ontwerp ontbreekt');
      const id = intRange(d.id, 1, 2147483647, 'ontwerp-ID');
      assert(!ids.has(id), 'Dubbel ontwerp-ID'); ids.add(id);
      assert(Object.prototype.hasOwnProperty.call(layouts,d.product), 'Onbekend product');
      assert(layouts[d.product].includes(d.layout), 'Ongeldige indeling voor product');
      assert(materials.includes(d.material), 'Ongeldig materiaal');
      assert(colors.includes(d.color), 'Ongeldige kleur');
      return {
        id, product: d.product,
        width_mm: intRange(d.width_mm, 400, 6000, 'breedte'),
        height_mm: intRange(d.height_mm, 400, 3500, 'hoogte'),
        material: string(d.material, 80, 'materiaal'),
        layout: string(d.layout, 80, 'indeling'),
        color: string(d.color, 80, 'kleur'),
        quantity: intRange(d.quantity, 1, 100, 'aantal'),
        location: string(d.location || '', 60, 'ruimte')
      };
    });
    const answers = {};
    for (const key of answerKeys) {
      const value = input.answers && Object.prototype.hasOwnProperty.call(input.answers, key) ? input.answers[key] : null;
      assert(validAnswers.includes(value), 'Ongeldig antwoord: ' + key);
      answers[key] = value;
    }
    return {
      source: 'kozijnklaar', request_id: input.requestId,
      disciplines: ['levering_montage'],
      kozijnklaar_details: {
        version: 'kozijnklaar-intake-v1',
        designs,
        benefit: { version: 'klikvoordeel-demo-v1', answers },
        situation: string(input.situation || '', 100, 'situatie'),
        notes: string(input.notes || '', 500, 'toelichting', true)
      }
    };
  }
  return Object.freeze({ build });
});
