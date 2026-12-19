import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';

const componentPath = path.resolve(process.cwd(), 'resources/views/components/tala-timetable.blade.php');
const componentSource = fs.readFileSync(componentPath, 'utf8');

function extractMethodSource(source, methodName) {
    const startPattern = new RegExp(`\\n\\s{8}${methodName}\\s*\\(`);
    const match = startPattern.exec(source);
    assert.ok(match, `Could not locate method ${methodName} in tala-timetable.blade.php`);

    let braceStart = source.indexOf('{', match.index);
    assert.ok(braceStart > match.index, `Could not locate opening brace for ${methodName}`);

    let depth = 0;
    for (let i = braceStart; i < source.length; i += 1) {
        if (source[i] === '{') depth += 1;
        else if (source[i] === '}') {
            depth -= 1;
            if (depth === 0) {
                return source.slice(match.index + 1, i + 1).trim();
            }
        }
    }

    throw new Error(`Unterminated method body for ${methodName}`);
}

function loadTimetableHelpers() {
    const methodNames = [
        'hasExceededDragThreshold',
        'snapTopOffsetToSlot',
        'computeFootprintStyle',
        'formatDragBlockedMessage',
    ];
    const objLiteral = `({ ${methodNames.map((name) => extractMethodSource(componentSource, name)).join(',\n')} })`;
    return vm.runInNewContext(objLiteral, { Math, Number, String, Array });
}

function createSampleSlots(count = 24, startMin = 420) {
    return Array.from({ length: count }, (_, index) => {
        const start = startMin + index * 30;
        const end = start + 30;
        const hh = String(Math.floor(start / 60)).padStart(2, '0');
        const mm = String(start % 60).padStart(2, '0');
        return {
            index,
            start,
            end,
            startsAt: `${hh}:${mm}`,
            top: (index / count) * 100,
            height: (1 / count) * 100,
        };
    });
}

test('hasExceededDragThreshold separates clicks from drags at 6px boundary', () => {
    const helpers = loadTimetableHelpers();

    assert.equal(helpers.hasExceededDragThreshold(100, 100, 100, 100), false);
    assert.equal(helpers.hasExceededDragThreshold(100, 100, 103, 104), false);
    assert.equal(helpers.hasExceededDragThreshold(100, 100, 106, 100), true);
    assert.equal(helpers.hasExceededDragThreshold(100, 100, 100, 106), true);
    assert.equal(helpers.hasExceededDragThreshold(100, 100, 105, 105), true);
});

test('snapTopOffsetToSlot clamps multi-hour meetings within day bounds', () => {
    const helpers = loadTimetableHelpers();
    const slots = createSampleSlots(24, 420); // 7:00 AM - 7:00 PM (12h)

    // 3-hour meeting (6 slots) grabbed near middle: card top aligns to slot 2 (8:00 AM)
    const middleSnap = helpers.snapTopOffsetToSlot(160, 100, 720, slots, 180);
    assert.equal(middleSnap.index, 2);
    assert.equal(middleSnap.slot.startsAt, '08:00');
    assert.equal(middleSnap.slotsSpanned, 6);

    // Dragging above top of column clamps to slot 0
    const topClamp = helpers.snapTopOffsetToSlot(40, 100, 720, slots, 180);
    assert.equal(topClamp.index, 0);
    assert.equal(topClamp.slot.startsAt, '07:00');

    // Dragging past bottom clamps so 3-hour class never overflows (24 - 6 = 18 -> 4:00 PM)
    const bottomClamp = helpers.snapTopOffsetToSlot(900, 100, 720, slots, 180);
    assert.equal(bottomClamp.index, 18);
    assert.equal(bottomClamp.slot.startsAt, '16:00');

    // Invalid grid returns null cleanly
    assert.equal(helpers.snapTopOffsetToSlot(120, 100, 0, slots, 60), null);
    assert.equal(helpers.snapTopOffsetToSlot(120, 100, 720, [], 60), null);
});

test('computeFootprintStyle preserves exact full-duration percentage without overflow', () => {
    const helpers = loadTimetableHelpers();

    const normal = helpers.computeFootprintStyle(25, 6, 24);
    assert.equal(normal.top, 25);
    assert.equal(normal.height, 25);

    const clamped = helpers.computeFootprintStyle(90, 6, 24);
    assert.equal(clamped.top, 90);
    assert.equal(clamped.height, 10);
});

test('formatDragBlockedMessage produces clear user-facing rejection copy', () => {
    const helpers = loadTimetableHelpers();

    assert.equal(
        helpers.formatDragBlockedMessage('GE 102', 'Thursday', '1:00 PM–4:00 PM', 'Room CL-1 is occupied by IT 101.'),
        'Cannot move GE 102 to Thursday 1:00 PM–4:00 PM: Room CL-1 is occupied by IT 101.'
    );
});

test('tala-timetable uses pointer-event drag attributes instead of fragile native button draggable=true', () => {
    assert.ok(componentSource.includes('data-tala-draggable="true"'));
    assert.ok(componentSource.includes('x-on:pointerdown="onMeetingPointerDown('));
    assert.ok(componentSource.includes('x-on:dragstart.prevent'));
    assert.ok(componentSource.includes('tala-timetable-drag-ghost'));
    assert.ok(componentSource.includes('tala-timetable-drop-footprint'));
    assert.ok(componentSource.includes('tala-timetable-drag-ghost__subline'));
    assert.ok(componentSource.includes('tala-timetable-drag-ghost__reason'));
    assert.ok(componentSource.includes('this.pendingDrag && this.pendingDrag.rootEl'));
    assert.ok(!/\sdraggable="true"/.test(componentSource));
    assert.ok(!componentSource.includes("dropEffect = this.isSlotAvailable(dayNumber, startsAt) ? 'move' : 'none'"));
});
