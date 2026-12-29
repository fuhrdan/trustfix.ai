from pathlib import Path
import unittest
import xml.etree.ElementTree as ET

ROOT=Path(__file__).resolve().parents[2]
FRONT=ROOT/'frontend'
SEO=ROOT/'deploy/production-seo'
PAGES=('privacy.php','terms.php','refund_policy.php')
NS={'s':'http://www.sitemaps.org/schemas/sitemap/0.9'}

class PublicPolicyTests(unittest.TestCase):
    def test_published_text(self):
        for name in PAGES:
            text=(FRONT/name).read_text()
            for fragment in ('TrustFix Technology Corp.', 't.tyler@trustfixai.com',
                             'December 29, 2026', 'Effective on publication',
                             'https://trustfixhome.com/'+name,
                             "header('X-Robots-Tag: noindex, nofollow')"):
                self.assertIn(fragment,text,name)
            for fragment in ('Draft for review','Review item:','draft_review','Pending confirmation','require __DIR__','apiRequest('):
                self.assertNotIn(fragment,text,name)
        privacy=(FRONT/'privacy.php').read_text()
        self.assertIn('does not sell personal data or share customer data for advertising',privacy)
        self.assertIn('does not use customer job information or photographs to train AI models',privacy)
        self.assertIn('Privacy appeal',privacy)
        refund=(FRONT/'refund_policy.php').read_text()
        self.assertIn('case by case',refund)
        self.assertIn('does not impose a general fixed cancellation fee or refund-request deadline',refund)

    def test_navigation_not_acceptance(self):
        for name in ('index.php','footer.php','register.php','pay_job.php'):
            text=(FRONT/name).read_text()
            for page in PAGES:
                self.assertIn('href="'+page+'"',text,name)
            self.assertNotIn('tfLegalReviewFields',text)
            self.assertNotIn('legal_reviewed',text)
        for name in ('register.php','pay_job.php'):
            text=(FRONT/name).read_text()
            self.assertIn('csrfField()',text)
            self.assertIn('requireValidCsrf()',text)

    def test_profiles(self):
        self.assertEqual((FRONT/'robots.txt').read_text(),'User-agent: *\nDisallow: /\n')
        self.assertEqual(ET.parse(str(FRONT/'sitemap.xml')).findall('s:url',NS),[])
        robots=(SEO/'robots.txt').read_text()
        self.assertIn('Disallow: /\n',robots)
        self.assertIn('Sitemap: https://trustfixhome.com/sitemap.xml',robots)
        self.assertNotIn('Allow: /\n',robots)
        for name in PAGES:
            self.assertIn('Allow: /'+name+'$',robots)
        locs=[x.text for x in ET.parse(str(SEO/'sitemap.xml')).findall('s:url/s:loc',NS)]
        self.assertEqual(locs,['https://trustfixhome.com/']+['https://trustfixhome.com/'+n for n in PAGES])

if __name__=='__main__':
    unittest.main(verbosity=2)
