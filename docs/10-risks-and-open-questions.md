# Risks and open questions

The biggest risk is that small owners won't pay monthly; validation in Phase 0 answers that before most of the code is written.

## Risks

| Risk | Fallback |
| --- | --- |
| Owners won't pay a monthly fee | Annual plan at a discount, or a per-learner fee taken at enrolment |
| NTSA builds its own school system or changes rules | Keep NTSA-facing features thin; the value is fees and scheduling |
| A competitor such as Zinen drops its price | Win on self-serve set-up, M-Pesa matching and support in person |
| SMS costs eat the margin | Bill SMS at cost plus margin; offer WhatsApp later |
| M-Pesa callbacks fail or arrive late | Store raw callbacks, retry, and keep a manual match screen |
| Learner ID and phone data leaks | Backups are encrypted (`BACKUP_ENCRYPTION_KEY_FILE`), staff access is limited by role, learners can be erased on request, closed schools are erased after `RETENTION_DAYS_AFTER_CLOSURE` (see [Privacy and consent](15-privacy-and-consent.md)) |

## Open questions

- Does the school need to register with the ODPC as a data processor, or does the platform (Albert) as the processor?
- Will NTSA allow any automated link to eCitizen, or must staff key data in by hand?
- Which SMS provider and sender ID, and who pays for the sender ID?
- Path (`/s/{slug}`) or subdomain (`{slug}.example.co.ke`) for schools? The docs assume the path form until decided. [Public school page](16-public-school-page.md) depends on this.
- Public school page: may a school take the full fee online, or only the deposit? Should **Admit** be automatic when the deposit is paid and nothing is flagged? What should the deposit add-on cost on Starter? See [Public school page](16-public-school-page.md#open-questions).
- Which domain will the app run on?

Record each answer here with the date and where it came from, then update the affected docs.

## Sources

- [Kenyans.co.ke: KNBS census of driving schools](https://www.kenyans.co.ke/news/129715-most-driving-schools-have-no-training-vehicles-ntsa-licences-knbs-census)
- [Nairobi Wire: new NTSA driving school rules](https://nairobiwire.com/2026/12/ntsa-driving-school-rules-unlicensed-schools.html)
- [Kenyans.co.ke: NTSA measures on driving school delays](https://www.kenyans.co.ke/news/129645-ntsa-announces-measures-end-delays-driving-school-services)
- [Zinen Technologies: driving school management system](https://zinentechnologies.com/services/driving-school-management-system/)
- [DrivoPilot on Capterra](https://www.capterra.com/p/10049713/DrivoPilot/)
- [Drive School Pro on G2](https://www.g2.com/products/drive-school-pro/reviews)
