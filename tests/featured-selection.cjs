const assert = require('node:assert/strict');
const { selectAnimals, modalSlug } = require('../assets/js/featured.js');
const cats = [
  { ANIMALID: 1, SPECIESID: 2, ANIMALNAME: 'Jaffa', DAYSONSHELTER: 80 },
  { ID: 2, SpeciesName: 'Cat', AnimalName: 'Disney & Princess', CODE: 'C02', DaysOnShelter: 12 },
  { ANIMALID: 3, SPECIESID: 2, ANIMALNAME: 'Saffron' },
  { ANIMALID: 4, SPECIESID: 1, ANIMALNAME: 'Dog', DAYSONSHELTER: 1 },
  { ANIMALID: 1, SPECIESID: 2, ANIMALNAME: 'Duplicate' },
  null, { SPECIESID: 2 }
];
const base = { catsOnly: true, count: 3 };
assert.deepEqual(selectAnimals(cats, { ...base, mode: 'manual', ids: '2,99,1,2,4' }), [cats[1], cats[0]]);
assert.deepEqual(selectAnimals(cats, { ...base, mode: 'manual', ids: '99' }), []);
assert.deepEqual(selectAnimals(cats, { ...base, mode: 'newest' }), [cats[1], cats[0], cats[2]]);
assert.deepEqual(selectAnimals(cats, { ...base, mode: 'newest', catsOnly: false, count: 1 }), [cats[3]]);
const stay = [
  ...cats, { ANIMALID: 5, SPECIESID: 2, DAYSONSHELTER: ' 122.0 ' },
  { ANIMALID: 6, SPECIESID: 2, DAYSONSHELTER: 122 },
  { ANIMALID: 7, SPECIESID: 2, DAYSONSHELTER: 0 },
  { ANIMALID: 8, SPECIESID: 2, DAYSONSHELTER: '' },
  { ANIMALID: 9, SPECIESID: 2, DAYSONSHELTER: -9 },
  { ANIMALID: 10, SPECIESID: 2, DAYSONSHELTER: true },
  { ANIMALID: 11, SPECIESID: 1, DAYSONSHELTER: 500 },
];
const ids = rows => rows.map(animal => animal.ANIMALID ?? animal.ID);
assert.deepEqual(ids(selectAnimals(stay, { ...base, mode: 'longest' })), [5, 6, 1]);
assert.deepEqual(ids(selectAnimals(stay, { ...base, mode: 'longest', count: 12 })), [5, 6, 1, 2, 7]);
assert.deepEqual(ids(selectAnimals(stay, { ...base, mode: 'longest', catsOnly: false, count: 1 })), [11]);
assert.deepEqual(selectAnimals([cats[2], stay[10]], { ...base, mode: 'longest' }), []);
assert.equal(selectAnimals(cats, { ...base, mode: 'random', count: 50 }, () => 0.1).length, 3);
assert.equal(selectAnimals(cats, { ...base, mode: 'random', count: 0 }).length, 1);
assert.deepEqual(selectAnimals({ error: 'Unavailable' }, base), []);
assert.equal(modalSlug(cats[1]), 'disney-and-princess-c02');
assert.equal(modalSlug({ ANIMALID: 42 }), '42');
console.log('PASS featured manual ordering, duplicate rejection, species filter, missing IDs, newest and longest-resident sorting, random count, empty responses and deep links');
