/**
 * Counted, declarative patches (P1, P2, P3, P4b, P5).
 *
 * Every patch declares how many times it expects to match, and a mismatch fails the
 * build. That count is the early-warning system: when a source releases and a
 * refactor moves or duplicates a target line, a silent zero-match patch is exactly
 * how the version gate would go inert with nobody noticing.
 */

import fs from 'node:fs';
import path from 'node:path';

/**
 * Apply every patch to the composed tree.
 *
 * @param {string} root    Composed plugin root.
 * @param {Array}  patches Patch definitions from patch-map.json.
 * @return {Array<{ id: string, ok: boolean, found: number, expect: number }>}
 */
export function applyPatches( root, patches ) {
	const report = [];

	for ( const p of patches ) {
		const file = path.join( root, p.file );

		if ( ! fs.existsSync( file ) ) {
			report.push( { id: p.id, ok: false, found: 0, expect: p.expect, missing: true } );
			continue;
		}

		const before = fs.readFileSync( file, 'utf8' );
		let found = 0;
		let after;

		if ( p.type === 'regex' ) {
			const re = new RegExp( p.pattern, 'gm' );
			after = before.replace( re, () => {
				found++;
				return p.replace;
			} );
		} else {
			const parts = before.split( p.find );
			found = parts.length - 1;
			after = parts.join( p.replace );
		}

		if ( found === p.expect ) {
			fs.writeFileSync( file, after );
		}

		report.push( { id: p.id, ok: found === p.expect, found, expect: p.expect } );
	}

	return report;
}
