import assert from 'node:assert/strict';
import test from 'node:test';
import { figuresOf, kindOf, numberOf, priceOf, shows, writesOf } from '../../resources/js/builder-figures.js';

test('a figure is a whole number and the unit after it', () => {
    for (const [text, value, suffix] of [['25+', 25, '+'], ['98%', 98, '%'], ['2.000+', 2000, '+'], ['2000', 2000, ''], [' 1.250.000 m² ', 1250000, 'm²'], ['120\u00a0tấn', 120, 'tấn'], ['24/7', 24, '/7'], ['0', 0, ''], ['500 khách hàng', 500, 'khách hàng']]) {
        assert.deepEqual(numberOf(text), { value, suffix }, text);
    }
    for (const text of ['', 'abc', '+25', '3,5 triệu', '1.5', '2.0000', '25 3', '-4', '9999999999999']) {
        assert.equal(numberOf(text), null, text);
    }
});

test('a price is whole dong, never a fraction; nothing is no price', () => {
    for (const [text, n] of [['3.500.000 đ', 3500000], ['3500000', 3500000], ['3.500.000', 3500000], ['3.500.000\u00a0₫', 3500000], ['3 500 000 VND', 3500000], ['0', 0], ['', 0]]) {
        assert.equal(priceOf(text), n, text);
        assert.ok(Number.isInteger(priceOf(text)));
    }
    for (const text of ['3,5 triệu', '3.5', 'Liên hệ', '3500000 đ/tháng', '-5', '9999999999999']) {
        assert.equal(priceOf(text), null, text);
    }
});

const STATS = { 'items.*.value': 'num' };
test('only a field the server offers is one, and a year counts itself', () => {
    const props = { items: [{ value: 25, suffix: '+' }, { kind: 'years', value: 2010 }, { kind: 'year', value: 2010 }, { kind: 'number', value: 3 }] };
    assert.deepEqual(figuresOf(STATS, props), ['items.0.value', 'items.3.value']);
    for (const path of ['items.1.value', 'items.2.value', 'items.9.value', 'items.0.suffix', 'items.0.label', '__proto__', 'constructor', '']) {
        assert.equal(kindOf(STATS, props, path), null, path);
    }
    assert.equal(kindOf(undefined, props, 'items.0.value'), null);
});

test('what is typed is written as the block stores it, and nothing when it says the same', () => {
    const stats = { items: [{ value: '25', suffix: '+' }] };
    assert.ok(shows('num', stats, 'items.0.value', '25+'));
    assert.ok(!shows('num', stats, 'items.0.value', '26+'));
    assert.deepEqual(writesOf('num', stats, 'items.0.value', '2.000 m²'), [['items.0.value', 2000], ['items.0.suffix', 'm²']]);
    assert.deepEqual(writesOf('num', stats, 'items.0.value', '25 +'), []);
    assert.deepEqual(writesOf('num', stats, 'items.0.value', '30+'), [['items.0.value', 30]]);
    assert.equal(writesOf('num', stats, 'items.0.value', 'nhiều'), 'fig_num');
    for (const text of ['1,5', '-5', '2000.000', '９９', '9999999999999']) {
        assert.equal(writesOf('num', stats, 'items.0.value', text), 'fig_whole', text);
    }
    const plans = { plans: [{ price: null }, { price: 500000 }] };
    assert.ok(shows('price', plans, 'plans.0.price', 'Liên hệ') && !shows('price', plans, 'plans.1.price', 'Liên hệ'));
    assert.deepEqual(writesOf('price', plans, 'plans.0.price', '3.500.000 đ'), [['plans.0.price', 3500000]]);
    assert.deepEqual(writesOf('price', plans, 'plans.1.price', ''), [['plans.1.price', 0]]);
    assert.equal(writesOf('price', plans, 'plans.1.price', '3,5 triệu'), 'fig_whole');
    assert.equal(writesOf('price', plans, 'plans.1.price', '3500000 đ/tháng'), 'fig_price');
    assert.equal(writesOf('price', plans, 'plans.1.price', 'Liên hệ'), 'fig_price');
    const contact = { phone: 'tel:0901234567', email: 'mailto:a@b.vn?subject=Hi' };
    assert.ok(shows('phone', contact, 'phone', '0901234567') && shows('email', contact, 'email', 'a@b.vn'));
    assert.deepEqual(writesOf('phone', contact, 'phone', '0912 345 678'), [['phone', '0912 345 678']]);
    assert.deepEqual(writesOf('phone', contact, 'phone', ''), [['phone', '']]);
    assert.equal(writesOf('phone', contact, 'phone', 'gọi tôi'), 'bad_phone');
    assert.deepEqual(writesOf('email', contact, 'email', 'c@d.vn'), [['email', 'mailto:c@d.vn?subject=Hi']]);
    assert.deepEqual(writesOf('email', { email: 'a@b.vn' }, 'email', 'c@d.vn'), [['email', 'c@d.vn']]);
    assert.equal(writesOf('email', contact, 'email', 'c@d'), 'bad_email');
});

test('a unit longer than the page prints is not cut in silence, and one stored before is left alone', () => {
    const long = { items: [{ value: 25, suffix: 'khách hàng' }] };
    assert.ok(shows('num', long, 'items.0.value', '25khách hà'));
    assert.deepEqual(writesOf('num', long, 'items.0.value', '30 khách hà'), [['items.0.value', 30]]);
    assert.deepEqual(writesOf('num', long, 'items.0.value', '30 khách hàng'), [['items.0.value', 30]], 'typed again whole');
    assert.equal(writesOf('num', long, 'items.0.value', '30 khách hàng quen'), 'fig_unit');
    assert.equal(writesOf('num', { items: [{ value: 25, suffix: '+' }] }, 'items.0.value', '500 khách hàng'), 'fig_unit');
});

test('a contact line stored as a link is read as the page prints it', () => {
    assert.ok(shows('phone', { phone: 'tel:0912%20345%20678' }, 'phone', '0912 345 678'));
    assert.ok(shows('email', { email: 'mailto:a%2Bb@c.vn?subject=Hi' }, 'email', 'a+b@c.vn'));
    assert.ok(shows('phone', { phone: 'tel:09%' }, 'phone', '09%'), 'what cannot be read so stays');
    const asks = { email: 'a@b.vn?subject=Hi' };
    assert.ok(shows('email', asks, 'email', 'a@b.vn'), 'what it asks for is not printed, link or not');
    assert.deepEqual(writesOf('email', asks, 'email', 'a@b.vn'), []);
    assert.deepEqual(writesOf('email', asks, 'email', 'c@d.vn'), [['email', 'c@d.vn?subject=Hi']]);
    assert.deepEqual(writesOf('email', asks, 'email', ''), [['email', '']]);
    assert.deepEqual(writesOf('email', { email: 'a@b.vn' }, 'email', 'c@d.vn?subject=Hi'), [['email', 'c@d.vn?subject=Hi']]);
    assert.deepEqual(writesOf('email', { email: 'mailto:a@b.vn' }, 'email', 'c@d.vn'), [['email', 'c@d.vn']]);
});
