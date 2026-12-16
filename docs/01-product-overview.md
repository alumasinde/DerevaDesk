# Product overview

## Summary

DerevaDesk is a web app that runs a Kenyan driving school: enrolments, fees paid in M-Pesa instalments, lesson bookings, and NTSA compliance. It is sold at KES 1,500 to 3,000 per branch per month.

Most of Kenya's 1,391 driving schools are small. They track learners in books and WhatsApp, chase fee balances by phone, and now face new NTSA rules on instructors and insurance. The bet is that a cheap, phone-friendly tool that collects fees and keeps a school compliant is worth a monthly fee to the owner.

The first customers are private schools with one to three branches in Nairobi and Kiambu.

## Market

The market is about 1,391 schools serving roughly 244,000 learners a year, and it is growing. The figures come from the KNBS 2026 survey as reported by [Kenyans.co.ke](https://www.kenyans.co.ke/news/129715-most-driving-schools-have-no-training-vehicles-ntsa-licences-knbs-census).

| Measure | Figure |
| --- | --- |
| Driving schools | 1,391 (1,305 private) |
| Learners in 2025 | 243,842 (up from 208,360 in 2024) |
| Learners in Nairobi | 70,225 |
| Schools with two cars or fewer | 74% |

New NTSA rules raise the cost of staying compliant. Each branch needs two instructors and comprehensive insurance on its training cars ([Nairobi Wire](https://nairobiwire.com/2026/12/ntsa-driving-school-rules-unlicensed-schools.html)). Schools have also been locked out of eCitizen services since 25 October while NTSA sorts out delays ([Kenyans.co.ke](https://www.kenyans.co.ke/news/129645-ntsa-announces-measures-end-delays-driving-school-services)).

## Competition

| Competitor | What it does | Gap |
| --- | --- | --- |
| [Zinen Technologies](https://zinentechnologies.com/services/driving-school-management-system/) | Full system configured per school in Nairobi: classes A to G, calendar, M-Pesa instalments, NTSA and eCitizen references, mock exams, certificates, SMS and WhatsApp, branches, student portal | No public price or self-serve sign-up; each school is scoped and set up by their team |
| Dereva Smart | Theory test practice for learners | Not a school management tool |
| NTSA eCitizen | Licences and test bookings | Government portal, no fees, lessons or fleet |
| Books, Excel, WhatsApp | What most schools use today | No reminders, no M-Pesa matching, no records |

No self-serve, monthly-priced product for small schools turned up in research. That is the opening.

Zinen already covers most features, so DerevaDesk has to win on speed of use, clear screens and self-serve set-up, not on a longer feature list. UK tools such as DrivoPilot (from £15 a month per instructor) and Drive School Pro set the bar for the diary and the instructor and pupil views. See [UX and dashboard](04-ux-and-dashboard.md).

## What makes DerevaDesk different

- **Self-serve:** a school signs up, picks its classes, and adds cars and instructors in under 15 minutes.
- **M-Pesa first:** STK push from the learner record, Paybill and Till payments matched automatically, receipts by SMS.
- **Compliance in view:** the owner sees at a glance whether every branch meets the two-instructor and insurance rules.
- **No app for learners:** an SMS link with a one-time code shows balance, lessons left and the next test date, and lets them pay.
- **Priced for small schools:** a monthly fee per branch, with a 30-day free trial.

## Pricing and plans

Price is per branch per month, paid by M-Pesa, with SMS billed at cost plus a small margin. These prices are estimates and need testing with owners.

| Plan | KES per branch per month | For | Includes |
| --- | --- | --- | --- |
| Starter | 1,500 | One branch, up to 2 cars | Enrolment, fees, M-Pesa, lessons, reminders |
| Standard | 2,000 | Up to 5 cars | Starter plus compliance alerts and reports |
| Multi-branch | 3,000 | Schools with several branches | Standard plus owner dashboard across branches |

A 30-day free trial lowers the risk for owners. At 100 schools on Standard, revenue is about KES 200,000 a month before SMS and hosting.

Each school uses its own Paybill or Till, so learner money never passes through the platform's account. That keeps the platform out of payment licensing. The platform's own subscription fee is the only money it collects.

## Go to market and validation

Sell in person first: visit schools in Nairobi and Kiambu, set up the first branch for the owner, and turn pilots into referrals.

- Start with two pilot schools, free for three months, in exchange for feedback and a reference.
- Pitch the new NTSA rules: the tool shows an owner they meet the two-instructor and insurance rules.
- Ask happy owners for introductions; driving school owners know each other through their associations.
- Use short Facebook and TikTok videos showing a fee reminder going out by SMS.

### Questions to ask five owners before building

- [ ] How do you track fees and balances today, and how much goes unpaid?
- [ ] How do learners pay you now: Paybill, Till, cash or bank?
- [ ] How do you book lessons and assign cars?
- [ ] What has the eCitizen lockout and the new NTSA rules cost you?
- [ ] Would you pay KES 2,000 a month per branch for this, and who decides?
- [ ] Have you tried any software before, and why did you stop?

The answers feed Phase 0 of the [build plan](08-build-plan.md). Record them in this doc or a linked notes file so later decisions can point to them.
