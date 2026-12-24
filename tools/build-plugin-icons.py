#!/usr/bin/env python3
"""Draw the W3PIE Roster Check icons, in the same style as W3PIE Games.

Writes wordpress/w3pie-roster-check/assets/icon/icon.svg (full color),
icon-128x128.png and icon-256x256.png for WordPress's Dashboard > Updates
screen, and tools/icon-preview.png (the icon beside the W3PIE Games icon,
when a W3PIE Games icon.svg is given as the first argument).

Needs cairosvg (python3 -m pip install cairosvg). Run from the repo root.
"""
import math
import os
import sys

import cairosvg

ROOT = os.path.join(os.path.dirname(__file__), '..')
OUT = os.path.join(ROOT, 'wordpress', 'w3pie-roster-check', 'assets', 'icon')

# The W3PIE Games palette, so the two plugins look like a set.
NAVY_TOP = '#123d6e'
NAVY_BOTTOM = '#0a2442'
PAPER = '#f6f0e1'
INK = '#0a2442'
AMBER = '#f5b301'
TEAL = '#3fd0c9'
LINE = '#9aa7b8'


def arc_band(cx, cy, r_in, r_out, a0, a1):
	"""A filled ring segment between angles a0 and a1 (degrees, 0 = right, clockwise)."""
	def pt(r, a):
		t = math.radians(a)
		return cx + r * math.cos(t), cy + r * math.sin(t)
	large = 1 if abs(a1 - a0) > 180 else 0
	x0, y0 = pt(r_out, a0)
	x1, y1 = pt(r_out, a1)
	x2, y2 = pt(r_in, a1)
	x3, y3 = pt(r_in, a0)
	return (f'M{x0:.2f} {y0:.2f}A{r_out} {r_out} 0 {large} 1 {x1:.2f} {y1:.2f}'
		f'L{x2:.2f} {y2:.2f}A{r_in} {r_in} 0 {large} 0 {x3:.2f} {y3:.2f}Z')


def waves(cx, cy, scale, color):
	out = []
	for r_in, r_out in ((22 * scale, 31 * scale), (40 * scale, 49 * scale)):
		out.append(f'<path d="{arc_band(cx, cy, r_in, r_out, -50, 50)}" fill="{color}"/>')
		out.append(f'<path d="{arc_band(cx, cy, r_in, r_out, 130, 230)}" fill="{color}"/>')
	return out


def color_svg():
	# A roster sheet: a "W3PIE" heading and three member rows, each with a
	# call sign line and a tick box, the top two ticked. An antenna rises
	# from the sheet's corner, sending out radio waves like the Games icon.
	p = []
	p.append(f'<defs><linearGradient id="bg" x1="0" y1="0" x2="0" y2="1">'
		f'<stop offset="0" stop-color="{NAVY_TOP}"/><stop offset="1" stop-color="{NAVY_BOTTOM}"/>'
		f'</linearGradient></defs>')
	p.append('<rect width="256" height="256" rx="52" fill="url(#bg)"/>')
	p += waves(186, 50, 1, TEAL)
	# Sheet.
	sx, sy, sw, sh = 38, 92, 140, 140
	p.append(f'<rect x="{sx}" y="{sy}" width="{sw}" height="{sh}" rx="10" fill="{PAPER}"/>')
	# Heading band reading W3PIE.
	p.append(f'<rect x="{sx}" y="{sy}" width="{sw}" height="34" rx="10" fill="{AMBER}"/>')
	p.append(f'<rect x="{sx}" y="{sy + 22}" width="{sw}" height="12" fill="{AMBER}"/>')
	p.append(f'<text x="{sx + sw / 2}" y="{sy + 25}" text-anchor="middle" '
		f'font-family="DejaVu Sans, Arial, sans-serif" font-weight="700" font-size="22" '
		f'letter-spacing="1" fill="{INK}">W3PIE</text>')
	# Member rows: tick box, then a line for the call sign.
	for i, ticked in enumerate((True, True, False)):
		y = sy + 48 + i * 30
		p.append(f'<rect x="{sx + 14}" y="{y}" width="20" height="20" rx="3" fill="none" stroke="{INK}" stroke-width="3"/>')
		p.append(f'<rect x="{sx + 44}" y="{y + 6}" width="{sw - 62}" height="8" rx="4" fill="{LINE}"/>')
		if ticked:
			p.append(f'<path d="M{sx + 16} {y + 10} l7 7 l14 -17" fill="none" stroke="{TEAL}" '
				f'stroke-width="6" stroke-linecap="round" stroke-linejoin="round"/>')
	# Antenna from the sheet's top right corner.
	ax = 186
	p.append(f'<rect x="{ax - 4}" y="50" width="8" height="{sy - 50 + 6}" rx="3" fill="{AMBER}"/>')
	p.append(f'<path d="M{ax - 16} {sy + 4}L{ax} {sy - 26}L{ax + 16} {sy + 4}Z" fill="{AMBER}"/>')
	p.append(f'<circle cx="{ax}" cy="50" r="10" fill="{AMBER}"/>')
	return ('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 256 256" width="256" height="256">'
		+ ''.join(p) + '</svg>')


def main():
	os.makedirs(OUT, exist_ok=True)
	svg = color_svg()
	with open(os.path.join(OUT, 'icon.svg'), 'w') as f:
		f.write(svg)
	for size in (128, 256):
		cairosvg.svg2png(bytestring=svg.encode(), write_to=os.path.join(OUT, f'icon-{size}x{size}.png'),
			output_width=size, output_height=size)
	# Preview beside the Games icon, if a W3PIE Games checkout is given.
	games = sys.argv[1] if len(sys.argv) > 1 else ''
	tiles = [('Roster Check', svg)]
	if games and os.path.exists(games):
		tiles.insert(0, ('W3PIE Games', open(games).read()))
	w = 40 + len(tiles) * 300
	body = [f'<rect width="{w}" height="380" fill="#f0f0f1"/>']
	for i, (name, s) in enumerate(tiles):
		x = 40 + i * 300
		inner = s.split('>', 1)[1].rsplit('</svg>', 1)[0]
		big = inner.replace('id="bg"', f'id="bg{i}"').replace('url(#bg)', f'url(#bg{i})')
		body.append(f'<svg x="{x}" y="30" width="256" height="256" viewBox="0 0 256 256">{big}</svg>')
		small = inner.replace('id="bg"', f'id="bg{i}s"').replace('url(#bg)', f'url(#bg{i}s)')
		body.append(f'<svg x="{x}" y="300" width="64" height="64" viewBox="0 0 256 256">{small}</svg>')
		body.append(f'<text x="{x + 80}" y="338" font-family="DejaVu Sans, Arial, sans-serif" font-size="18" fill="#1d2327">{name}</text>')
	preview = f'<svg xmlns="http://www.w3.org/2000/svg" width="{w}" height="380">' + ''.join(body) + '</svg>'
	cairosvg.svg2png(bytestring=preview.encode(), write_to=os.path.join(ROOT, 'tools', 'icon-preview.png'))


if __name__ == '__main__':
	main()
