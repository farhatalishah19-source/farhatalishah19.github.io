#!/usr/bin/env python3
"""Build the static pages of gulfhometutor.com: city and subject landing pages, blog,
Privacy Policy, Terms & Conditions, and sitemap.xml.

Run from the repository root:  python3 tools/build_gulf_pages.py
Output goes into gulf-home-tutor/ (one folder per page, each with index.html).
"""
import html, json, os, sys, datetime
sys.path.insert(0, os.path.dirname(__file__))
from gulf_pages_data import RATES, CITIES, SUBJECT_PAGES, BLOG

SITE = "https://gulfhometutor.com"
OUT = os.path.join(os.path.dirname(__file__), "..", "gulf-home-tutor")
TODAY = datetime.date.today().isoformat()
E = html.escape
PLANS = [("Starter", 1000), ("Standard", 1500), ("Intensive", 2500)]
LMS_FEE = 5000

def conv(pkr, cur):
    rate, step, dec = RATES[cur]
    v = max(step, round(pkr / rate / step) * step)
    return f"{cur} {v:,.{dec}f}" if cur != "PKR" else f"Rs. {v:,.0f}"

def city_path(c): return f"/o-level-igcse-tutors-{c['slug']}/"

CSS = """:root{--navy:#123a63;--navy2:#0f2f52;--teal:#1a7f8e;--tb:#1ba6a8;--td:#14878a;--soft:#e3f4f4;--ink:#16263a;--muted:#5d6b7c;--line:#dfe5ec;--bg:#f3f6f9}
*{box-sizing:border-box;margin:0;padding:0}body{font-family:"Barlow",system-ui,sans-serif;color:var(--ink);background:var(--bg);line-height:1.6;font-size:17px}
a{color:inherit}.wrap{max-width:1080px;margin:0 auto;padding:0 20px}
header{background:#fff;border-bottom:1px solid var(--line)}header .wrap{display:flex;justify-content:space-between;align-items:center;min-height:68px;gap:12px;flex-wrap:wrap}
.logo{font-weight:700;font-size:22px;color:var(--navy);text-decoration:none}nav{display:flex;gap:18px;flex-wrap:wrap;font-weight:500}nav a{text-decoration:none}nav a:hover{color:var(--td)}
.btn{display:inline-block;background:var(--tb);color:#fff;text-decoration:none;font-weight:600;padding:11px 20px;border-radius:6px}.btn:hover{background:var(--td)}
.btn.wa{background:#22b35e}.btn.ghost{background:transparent;border:1.5px solid #fff}
.hero{background:linear-gradient(100deg,var(--navy),#164a72 45%,var(--teal));color:#fff;padding:52px 0}
.hero h1{font-size:clamp(30px,4.5vw,44px);line-height:1.15}.hero p{color:#d8e7f2;margin-top:10px;max-width:720px;font-size:19px}
.hero .cta{display:flex;gap:12px;margin-top:22px;flex-wrap:wrap}
.crumbs{font-size:14px;color:#bcd3e4;margin-bottom:10px}.crumbs a{color:#bcd3e4}
main .wrap{padding-top:36px;padding-bottom:40px}
article,.card{background:#fff;border:1px solid var(--line);border-radius:12px;padding:26px;margin-bottom:20px}
h2{color:var(--navy);font-size:26px;margin:22px 0 10px;line-height:1.25}h2:first-child{margin-top:0}h3{color:var(--navy);margin:16px 0 6px}
p{margin:8px 0}ul{margin:8px 0 8px 22px}li{margin:4px 0}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px;margin:14px 0}
.price{background:var(--soft);border-radius:10px;padding:16px;text-align:center}.price b{display:block;font-size:26px;color:var(--navy)}
.links{display:flex;flex-wrap:wrap;gap:8px}.links a{background:#fff;border:1px solid var(--line);border-radius:6px;padding:6px 10px;text-decoration:none;font-size:15px}
.links a:hover{border-color:var(--tb);color:var(--td)}
.note{font-size:14px;color:var(--muted)}
.post-list a{display:block;text-decoration:none;padding:14px 0;border-bottom:1px solid var(--line)}.post-list a b{color:var(--navy);font-size:20px}
footer{background:var(--navy2);color:#b9cadb;padding:34px 0;font-size:15px}footer a{color:#e3edf6}footer .cols{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:20px}
footer h4{color:#fff;margin-bottom:8px}footer ul{list-style:none;margin:0}footer .copy{border-top:1px solid rgba(255,255,255,.12);margin-top:22px;padding-top:14px;font-size:14px}
@media (max-width:640px){body{font-size:16px}article,.card{padding:18px}}"""

def page(path, title, desc, body, ld=None, crumbs=None, hero_h1=None, hero_p=None):
    url = SITE + path
    ld_html = f'<script type="application/ld+json">{json.dumps(ld, ensure_ascii=False).replace("</", "<\\/")}</script>' if ld else ""
    crumb = ""
    if crumbs:
        crumb = '<div class="crumbs">' + " › ".join(f'<a href="{E(u)}">{E(n)}</a>' if u else E(n) for n, u in crumbs) + "</div>"
    city_links = "".join(f'<a href="{city_path(c)}">{E(c["city"])}</a>' for c in CITIES)
    subj_links = "".join(f'<a href="/{s["slug"]}/">{E(s["h1"].replace("Online ", ""))}</a>' for s in SUBJECT_PAGES)
    return f"""<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{E(title)}</title>
<meta name="description" content="{E(desc)}">
<meta name="robots" content="index, follow, max-image-preview:large">
<link rel="canonical" href="{url}">
<meta property="og:type" content="website"><meta property="og:site_name" content="Gulf Home Tutor">
<meta property="og:title" content="{E(title)}"><meta property="og:description" content="{E(desc)}">
<meta property="og:url" content="{url}"><meta property="og:image" content="{SITE}/og-image.jpg">
<meta name="twitter:card" content="summary_large_image">
<meta name="theme-color" content="#123a63">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Barlow:wght@400;500;600;700&display=swap">
<style>{CSS}</style>
{ld_html}
</head>
<body>
<header><div class="wrap"><a class="logo" href="/">Gulf Home Tutor</a>
<nav><a href="/#tutors">Find Tutors</a><a href="/#subjects">Subjects</a><a href="/#pricing">Pricing</a><a href="/blog/">Blog</a><a class="btn" href="/#book">Book a Tutor</a></nav></div></header>
<section class="hero"><div class="wrap">{crumb}<h1>{E(hero_h1 or title)}</h1>{f"<p>{E(hero_p)}</p>" if hero_p else ""}
<div class="cta"><a class="btn" href="/#book">Book a free demo class</a><a class="btn wa" href="https://wa.me/923101057732" target="_blank" rel="noopener">WhatsApp us</a></div></div></section>
<main><div class="wrap">{body}
<div class="card"><h2>Online tutors across the Gulf</h2><div class="links">{city_links}</div>
<h3>Popular subjects</h3><div class="links">{subj_links}<a href="/blog/">Blog</a></div></div>
</div></main>
<footer><div class="wrap"><div class="cols">
<div><h4>Gulf Home Tutor</h4><p>Online one-to-one tutoring for students in the UAE, Saudi Arabia, Qatar, Kuwait, Oman and Bahrain.</p></div>
<div><h4>Explore</h4><ul><li><a href="/#tutors">Find Tutors</a></li><li><a href="/#book">Book a Tutor</a></li><li><a href="/#student">Register as a Student</a></li><li><a href="/#teach">Register as a Teacher</a></li><li><a href="/blog/">Blog</a></li></ul></div>
<div><h4>Contact</h4><ul><li>WhatsApp: +92 310 1057732</li><li>gulfhometutor@gmail.com</li><li><a href="/privacy-policy/">Privacy Policy</a></li><li><a href="/terms/">Terms &amp; Conditions</a></li></ul></div>
</div><div class="copy">© {datetime.date.today().year} Gulf Home Tutor. All rights reserved.</div></div></footer>
</body>
</html>
"""

def write(path, content):
    d = os.path.join(OUT, path.strip("/"))
    os.makedirs(d, exist_ok=True)
    with open(os.path.join(d, "index.html"), "w", encoding="utf-8") as f:
        f.write(content)

def ul(items): return "<ul>" + "".join(f"<li>{E(i)}</li>" for i in items) + "</ul>"

def prices(cur):
    cards = "".join(f'<div class="price">{n}<b>{E(conv(p, cur))}</b>per hour</div>' for n, p in PLANS)
    return f'<div class="grid">{cards}</div><p class="note">One-time LMS subscription: {E(conv(LMS_FEE, cur))}, valid for life. Converted prices are approximate; the website shows prices in your own currency.</p>'

pages = []

# ---------------- city pages ----------------
for c in CITIES:
    path = city_path(c)
    title = f"O Level & IGCSE Tutors in {c['city']} (Online) | Gulf Home Tutor"
    desc = f"Online O Level, IGCSE and A Level tutors for students in {c['city']}, {c['country']}. One-to-one classes on our LMS, prices in {c['cur']}, free demo class."
    faqs = [
        (f"Do your tutors visit homes in {c['city']}?", f"No. All our classes are online on our LMS, so students anywhere in {c['city']} can join from home. Every lesson is recorded and monitored 24/7 for safety."),
        (f"Which curricula do you teach in {c['city']}?", f"British IGCSE, O Level and A Level, American (AP and SAT), IB, Indian CBSE, Pakistani FBISE, and the {c['ministry']} curriculum."),
        ("Is there a free trial?", "Yes. Every student gets a free demo class with the tutor before paying. After you confirm, the fee for the booked classes is paid in advance."),
        ("What time are the classes?", f"You choose the time. Our booking page shows each tutor's available hours in {c['tz']}, so there is no time-zone confusion."),
    ]
    body = f"""<article>
<h2>One-to-one online tutoring for students in {E(c['city'])}</h2>
<p>{E(c['local'])}</p>
<p>All lessons are live, one-to-one and online on our LMS, so there is no travel. Students in {E(c['areas'])} and the rest of {E(c['country'])} join from home, and every lecture is uploaded so it can be watched again before a test.</p>
<h2>Subjects and exams</h2>
{ul(["O Level and IGCSE: Mathematics, Additional Mathematics, Physics, Chemistry, Biology, English, Economics, Business, Accounting, Computer Science",
     "AS and A Level: Mathematics, Further Mathematics, Physics, Chemistry, Biology, Economics, Computer Science",
     f"{c['ministry']} subjects, including Arabic and Islamic Education",
     f"Exam preparation: {c['exams']}",
     "Quran with Tajweed and Hifz, and Islamic Studies"])}
<h2>Prices in {E(c['cur'])}</h2>
{prices(c['cur'])}
<h2>How it works</h2>
{ul(["Pick a date and time in " + c['tz'] + " on our Book a Tutor page", "See every tutor who is free at that time, with their subjects and description", "Take a free demo class", "After you confirm, pay for the classes you book (100% in advance)", "Learn on our LMS with pre- and post-assessments, exam practice and weekly progress reports"])}
<h2>Frequently asked questions</h2>
{"".join(f"<h3>{E(q)}</h3><p>{E(a)}</p>" for q, a in faqs)}
</article>"""
    ld = {"@context": "https://schema.org", "@graph": [
        {"@type": "Service", "name": f"Online O Level & IGCSE tutoring in {c['city']}", "serviceType": "Online tutoring",
         "areaServed": {"@type": "City", "name": c["city"]}, "provider": {"@type": "EducationalOrganization", "name": "Gulf Home Tutor", "url": SITE + "/"},
         "url": SITE + path},
        {"@type": "FAQPage", "mainEntity": [{"@type": "Question", "name": q, "acceptedAnswer": {"@type": "Answer", "text": a}} for q, a in faqs]},
        {"@type": "BreadcrumbList", "itemListElement": [{"@type": "ListItem", "position": 1, "name": "Home", "item": SITE + "/"}, {"@type": "ListItem", "position": 2, "name": f"Tutors in {c['city']}", "item": SITE + path}]}]}
    write(path, page(path, title, desc, body, ld, crumbs=[("Home", "/"), (f"Tutors in {c['city']}", None)],
                     hero_h1=f"Online O Level & IGCSE Tutors in {c['city']}",
                     hero_p=f"Verified tutors for {c['city']} students: British, American, IB, CBSE, Pakistani and {c['country']} national curricula. Free demo class, prices in {c['cur']}."))
    pages.append(path)

# ---------------- subject pages ----------------
for s in SUBJECT_PAGES:
    path = f"/{s['slug']}/"
    body = f"""<article><h2>{E(s['h1'])}</h2><p>{E(s['intro'])}</p>
<h2>What your child gets</h2>{ul(s['points'])}
<h2>Prices</h2><p>Prices are shown on our website in your own currency. For example:</p>
<div class="grid"><div class="price">UAE<b>{E(conv(1500,'AED'))}</b>per hour (Standard)</div><div class="price">Saudi Arabia<b>{E(conv(1500,'SAR'))}</b>per hour (Standard)</div><div class="price">Kuwait<b>{E(conv(1500,'KWD'))}</b>per hour (Standard)</div></div>
<h2>Safe online classes</h2><p>All classes are one-to-one and online on our LMS, recorded and monitored 24/7. Tutors never share or ask for personal contact details. Every tutor's degree and ID are checked before they appear on our website.</p>
<h2>Frequently asked questions</h2>
<h3>Can I try a class first?</h3><p>Yes. Every new student gets a free demo class with the tutor. You pay only after you confirm, and the fee for the booked classes is paid in advance.</p>
<h3>How do I choose a time?</h3><p>On our Book a Tutor page you pick a date and time in your own time zone, and we show every tutor who is free then, with their subjects, experience and description.</p>
<h3>Do you follow my child's school syllabus?</h3><p>Yes. Tell us the curriculum and exam board (for example Cambridge, Pearson Edexcel, IB, CBSE or FBISE) and the tutor follows the same syllabus, using past papers and the school's topic order.</p>
<h3>Which countries do you teach in?</h3><p>Students join from the UAE, Saudi Arabia, Qatar, Kuwait, Oman, Bahrain, Pakistan and elsewhere. Prices on our website are shown in your local currency.</p></article>"""
    ld = {"@context": "https://schema.org", "@type": "Service", "name": s["title"], "serviceType": "Online tutoring", "description": s["desc"],
          "areaServed": ["AE", "SA", "QA", "KW", "OM", "BH"], "provider": {"@type": "EducationalOrganization", "name": "Gulf Home Tutor", "url": SITE + "/"}, "url": SITE + path}
    write(path, page(path, s["title"] + " | Gulf Home Tutor", s["desc"], body, ld, crumbs=[("Home", "/"), (s["h1"], None)], hero_h1=s["h1"], hero_p=s["desc"]))
    pages.append(path)

# ---------------- blog ----------------
def render_block(kind, v):
    if kind == "h2": return f"<h2>{E(v)}</h2>"
    if kind == "ul": return ul(v)
    return f"<p>{E(v)}</p>"

for b in BLOG:
    path = f"/blog/{b['slug']}/"
    body = "<article>" + f'<p class="note">Published {E(b["date"])} · Gulf Home Tutor</p>' + "".join(render_block(k, v) for k, v in b["body"]) + "</article>"
    ld = {"@context": "https://schema.org", "@type": "Article", "headline": b["title"], "description": b["desc"], "datePublished": b["date"], "dateModified": b["date"],
          "author": {"@type": "Organization", "name": "Gulf Home Tutor"}, "publisher": {"@type": "Organization", "name": "Gulf Home Tutor", "logo": {"@type": "ImageObject", "url": SITE + "/og-image.jpg"}},
          "image": SITE + "/og-image.jpg", "mainEntityOfPage": SITE + path}
    write(path, page(path, b["title"] + " | Gulf Home Tutor", b["desc"], body, ld, crumbs=[("Home", "/"), ("Blog", "/blog/"), (b["title"], None)], hero_h1=b["title"], hero_p=b["desc"]))
    pages.append(path)
blog_body = '<article><h2>Latest articles</h2><div class="post-list">' + "".join(
    f'<a href="/blog/{b["slug"]}/"><b>{E(b["title"])}</b><br><span class="note">{E(b["desc"])}</span></a>' for b in BLOG) + "</div></article>"
write("/blog/", page("/blog/", "Blog: Study Tips for Gulf Students | Gulf Home Tutor", "Study tips, curriculum guides and exam advice for O Level, IGCSE, A Level and CBSE students in the Gulf.",
                     blog_body, {"@context": "https://schema.org", "@type": "Blog", "name": "Gulf Home Tutor Blog", "url": SITE + "/blog/"},
                     crumbs=[("Home", "/"), ("Blog", None)], hero_h1="Gulf Home Tutor Blog", hero_p="Study tips, curriculum guides and exam advice for students and parents in the Gulf."))
pages.append("/blog/")

# ---------------- legal ----------------
PRIVACY = [
 ("h2", "Who we are"), ("p", "Gulf Home Tutor (gulfhometutor.com) provides one-to-one online tutoring for students in the UAE, Saudi Arabia, Qatar, Kuwait, Oman, Bahrain and elsewhere. This policy explains what personal information we collect, why, and how we protect it. Contact: gulfhometutor@gmail.com or WhatsApp +92 310 1057732."),
 ("h2", "Information we collect"),
 ("ul", ["Students and parents: student and parent names, email, phone / WhatsApp number, grade, curriculum, subjects, country and city, and any notes you give us",
         "Bookings: chosen date and time, tutor, subjects, plan, discount code, and the time you agreed to our Student Safety Policy",
         "Tutors: full name, email, phone, CNIC number, gender, university, current degree, documents (degree certificate and CNIC copies), teaching profile, availability, and optional photo and intro video",
         "Reviews that parents write after a completed class",
         "Invoices and payment records (amount, currency, payment method and date). We do not store card numbers",
         "Technical data: IP address for security and to limit abuse; and, if enabled, anonymous usage statistics through Google Analytics and the Meta Pixel"]),
 ("h2", "How we use it"),
 ("ul", ["To match students with tutors, arrange demo classes and confirm bookings", "To send booking confirmations, class reminders, invoices, receipts and password-reset emails",
         "To verify tutors' qualifications and identity before approving them", "To keep classes safe, including recording and monitoring lessons on our LMS",
         "To improve our website and understand which pages are useful"]),
 ("h2", "What is shown publicly"),
 ("p", "On the website, tutors appear only with their first name and last initial, subjects, experience, degree title, availability, rating, approved reviews (with the reviewer's first name and country) and, if approved, a photo and intro video. Tutors' phone numbers, emails, CNIC numbers and documents are never shown. Students' details are never shown."),
 ("h2", "Sharing"),
 ("p", "We do not sell personal information. Tutors do not receive parents' or students' contact details; all communication goes through Gulf Home Tutor. We use service providers only where needed to run the service, such as our hosting provider, our email provider, our LMS, and, if enabled, Google Analytics and Meta. We may share information if the law requires it, or to protect a child's safety."),
 ("h2", "Class recordings"),
 ("p", "All lessons on our LMS are recorded and monitored 24/7 for the safety of students. Recordings are used for safety, quality and dispute resolution, and for students to rewatch lectures."),
 ("h2", "Children"),
 ("p", "Many of our students are children. A parent or guardian should register and book on behalf of a child under 18 and agree to the Student Safety Policy."),
 ("h2", "Security and retention"),
 ("p", "Personal data and documents are stored on our own server outside the public website folder, access to the admin panel is password protected, and data is backed up daily. We keep information while an account is active and for as long as needed for accounting and safety, and then delete it."),
 ("h2", "Your rights"),
 ("p", "You can ask us to see, correct or delete your personal information by emailing gulfhometutor@gmail.com. You can also reset your password at any time from the login page."),
 ("h2", "Cookies"),
 ("p", "We use a session cookie to keep you logged in, and your browser stores your chosen language and currency. If analytics are enabled, Google Analytics and the Meta Pixel set their own cookies to measure visits."),
 ("h2", "Changes"),
 ("p", "We may update this policy. The date at the top shows when it last changed."),
]
TERMS = [
 ("h2", "About these terms"), ("p", "These terms apply when you use gulfhometutor.com, register as a student or tutor, book a class, or pay an invoice. By doing so you agree to them."),
 ("h2", "Our service"), ("p", "Gulf Home Tutor connects students with verified tutors for one-to-one online classes on our LMS. There are no in-person classes or home visits."),
 ("h2", "Free demo class"), ("p", "Each new student can take a free demo class before paying. Fees start only after you confirm."),
 ("h2", "Fees and payment"),
 ("ul", ["After confirmation, 100% of the fee for the classes you book is paid in advance, using the payment options on your invoice",
         "The LMS has a one-time subscription fee of Rs. 5,000 (or the equivalent in your currency), valid for life",
         "Prices on the website are shown in your local currency for convenience and are approximate; your invoice states the final amount",
         "Discount and referral codes apply as described when the code is given and cannot be combined unless we say so"]),
 ("h2", "Rescheduling and cancellations"),
 ("p", "If a class is cancelled by us or the tutor, we will reschedule it or credit it to a later class. If you need to reschedule, tell us at least 12 hours before the class. Requests to cancel classes that are already paid are reviewed case by case."),
 ("h2", "Safety rules for students and parents"),
 ("ul", ["Classes are recorded and monitored 24/7", "Do not share personal contact details with the tutor, and do not contact the tutor outside Gulf Home Tutor", "Report anything that worries you to us straight away"]),
 ("h2", "Rules for tutors"),
 ("ul", ["Tutors must provide true information and documents, and agree to the Teacher Code of Conduct",
         "Tutors must never share their personal details with students or ask students or parents for theirs",
         "Any harassment, or any breach of these rules found in a recording or reported, leads to immediate termination and legal action",
         "Tutors are paid for completed classes at the rate agreed with Gulf Home Tutor"]),
 ("h2", "Reviews"), ("p", "Parents can review a tutor after a completed class. Reviews must be honest and polite. We may decline reviews that contain personal details, offensive content or content unrelated to the class."),
 ("h2", "Accounts"), ("p", "Keep your password private. You are responsible for activity on your account. We may suspend accounts that break these terms."),
 ("h2", "Liability"), ("p", "We work hard to provide good tutors and a reliable service, but we cannot guarantee exam results. Our liability for any claim is limited to the fees you paid for the classes concerned."),
 ("h2", "Contact"), ("p", "Questions about these terms: gulfhometutor@gmail.com or WhatsApp +92 310 1057732."),
]
for path, title, h1, blocks, desc in [
    ("/privacy-policy/", "Privacy Policy | Gulf Home Tutor", "Privacy Policy", PRIVACY, "How Gulf Home Tutor collects, uses and protects the personal information of students, parents and tutors."),
    ("/terms/", "Terms & Conditions | Gulf Home Tutor", "Terms & Conditions", TERMS, "The terms for using Gulf Home Tutor: free demo class, advance payment, LMS subscription, safety rules, reviews and accounts.")]:
    body = f'<article><p class="note">Last updated: {TODAY}</p>' + "".join(render_block(k, v) for k, v in blocks) + "</article>"
    write(path, page(path, title, desc, body, None, crumbs=[("Home", "/"), (h1, None)], hero_h1=h1))
    pages.append(path)

# ---------------- sitemap ----------------
urls = [("/", "1.0")] + [(p, "0.8" if p.startswith("/o-level") or p in [f"/{s['slug']}/" for s in SUBJECT_PAGES] else "0.6") for p in pages]
sm = '<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n' + "".join(
    f"  <url>\n    <loc>{SITE}{p}</loc>\n    <lastmod>{TODAY}</lastmod>\n    <priority>{pr}</priority>\n  </url>\n" for p, pr in urls) + "</urlset>\n"
with open(os.path.join(OUT, "sitemap.xml"), "w") as f:
    f.write(sm)
print(f"built {len(pages)} pages + sitemap ({len(urls)} URLs)")
for p in pages: print("  ", p)
