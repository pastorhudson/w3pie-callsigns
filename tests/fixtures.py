"""Build small fake FCC files in the real ULS layout for tests."""

import io
import zipfile


def hd(usi, call, status="A", grant="01/15/2020", expire="01/15/2030", cancel="", service="HA"):
    f = [""] * 59
    f[0], f[1], f[4], f[5], f[6], f[7], f[8], f[9] = "HD", usi, call, status, service, grant, expire, cancel
    return "|".join(f)


def en(usi, call, first, last, frn, etype="L"):
    f = [""] * 30
    f[0], f[1], f[4], f[5] = "EN", usi, call, etype
    f[7], f[8], f[10], f[22] = f"{last.upper()}, {first.upper()}", first.upper(), last.upper(), frn
    return "|".join(f)


def am(usi, call, op_class, prev_call="", prev_class=""):
    f = [""] * 18
    f[0], f[1], f[4], f[5], f[15], f[16] = "AM", usi, call, op_class, prev_call, prev_class
    return "|".join(f)


def make_zip(licenses, extra_en=(), raw_en="", gmrs=False):
    """licenses: list of dicts with usi, call, first, last, frn, cls, status..."""
    hd_lines, en_lines, am_lines = [], [], []
    for l in licenses:
        hd_lines.append(hd(l["usi"], l["call"], l.get("status", "A"), l.get("grant", "01/15/2020"),
                           l.get("expire", "01/15/2030"), l.get("cancel", ""), "ZA" if gmrs else "HA"))
        en_lines.append(en(l["usi"], l["call"], l["first"], l["last"], l["frn"]))
        am_lines.append(am(l["usi"], l["call"], l.get("cls", "G"), l.get("prev", ""), l.get("prev_cls", "")))
    en_lines += list(extra_en)
    buf = io.BytesIO()
    with zipfile.ZipFile(buf, "w", zipfile.ZIP_DEFLATED) as zf:
        zf.writestr("HD.dat", "\r\n".join(hd_lines) + "\r\n")
        zf.writestr("EN.dat", "\r\n".join(en_lines) + "\r\n" + raw_en)
        if not gmrs:  # the GMRS file has no amateur (AM) records
            zf.writestr("AM.dat", "\r\n".join(am_lines) + "\r\n")
        zf.writestr("CO.dat", "")
    buf.seek(0)
    return buf
