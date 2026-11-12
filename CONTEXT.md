# Systema-Sanscriticum

Laravel platform for samskrte.ru: study cabinet, courses and payments, homework, dictionary, SRS, landings, lectures, support, teacher finance.

## Language

**cabinet**:
Student self-service area where a learner sees course progress, lessons and homework.
_Avoid_: profile, account, dashboard

**lesson**:
A single study unit inside a course block, unlocked by access keys.
_Avoid_: lecture, module (for recorded lecture files use lecture-builder)

**payment**:
A webhook-confirmed movement of money accepted as paid.
_Avoid_: promise, checkout, order (checkout is initiation, not payment)

**promise**:
An initiated checkout commitment before money movement is confirmed.
_Avoid_: payment, invoice

**payout**:
A teacher-canon payment computed from period receipts.
_Avoid_: salary (reserved for contract terms), refund

**support rule**:
A scoped support instruction visible to helpdesk agents.
_Avoid_: prompt, pilot rule

**course**:
A teaching program that may have multiple intakes and student groups.
_Avoid_: intake when referring to the whole program

**intake**:
A new group entering an existing course at a stated start date and regular lesson time.
_Avoid_: course when referring only to a new start of the same program

**application**:
A recorded intention to participate in a specific intake. It does not establish payment, course access or a guaranteed place.
_Avoid_: paid enrollment, confirmed reservation

**book club**:
A one-off payment for shipping physical books already bought in the planeta.ru campaign (storefront name «Книжный клуб»); covers shipment only — no course access, no membership.
_Avoid_: club (the subscription club), product sale

**campaign pickup**:
Free in-person handout of campaign books in Moscow by prior arrangement, the no-cost alternative to paid shipment.
_Avoid_: delivery, courier

**delivery tariff**:
The price of shipping a book parcel, set by destination (RF, abroad) and weight band; independent of the book price already paid in the campaign.
_Avoid_: book price, carrier cost

**campaign order**:
A row of the planeta.ru campaign export linking a backer to the books they bought; the key for matching a delivery payment to the books to send.
_Avoid_: shop order, payment

_Created: 09-11-2026 · Last updated: 12-11-2026_

_Dr. Mārcis Gasūns_
