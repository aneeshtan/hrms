<?php

namespace App\Hr\Hiring;

/**
 * The standard offer letter HR starts from, about 4,000 words. Words in {curly brackets} are filled in from the offer;
 * parts in [square brackets] are for HR to complete or remove before the letter can be issued. A short line on its own
 * is a heading in the printed letter.
 */
final class OfferLetterTemplate
{
    /** The short letter used before the full one; a saved template still equal to it is treated as not changed. */
    public const SHORT = "Dear {name},\n\n"
        ."We are pleased to offer you the position of {designation} with {company}, starting on {start_date}.\n\n"
        ."Your total monthly salary will be {currency} {gross}: basic salary {basic}, housing allowance {housing}, transport allowance {transport} and other allowances {other}.\n\n"
        ."The first {probation_months} months of your employment are a probation period. After it, either side gives {notice} of notice to end the employment.\n\n"
        ."This offer is subject to [conditions, for example visa approval and satisfactory references].\n\n"
        .'Please confirm that you accept this offer by signing and returning a copy of this letter.';

    public const TEXT = <<<'LETTER'
Dear {name},

Following our recent conversations, we are delighted to offer you employment with {company} as {designation}. Everyone who met you during the selection process was impressed by your experience and by the way you think about the work, and we believe you will make a real difference to our team and to the customers who rely on us.

This letter sets out the main terms of the offer. Please read it carefully. It explains your role, your pay and benefits, the hours and leave you can expect, the rules that protect our customers, our company and you, and how the employment can be ended by either side. Where something is not covered here, our policies, the employment contract issued under the labour law of the country where you work, and that law itself apply. If anything in this letter is unclear, please ask us before you sign. We would much rather answer a question now than leave you unsure.

Your position

You are offered the position of {designation} at grade {grade}. Your main responsibilities will be explained in the job description you will receive on your first day, and your manager will go through them with you during your first week. In summary, you will be expected to [summary of the main duties of the role, in two or three sentences].

Our business moves quickly, and no job description can list everything that a working day may bring. From time to time you may be asked to take on other reasonable duties that suit your skills and experience, to support colleagues in other teams or branches, or to cover for someone who is away. We will always try to agree such changes with you, and any lasting change to your role will be confirmed to you in writing.

Your manager and your team

You will report to [name and title of the reporting manager]. Your manager is your first point of contact for your daily work, your goals, your leave and any concern you may have. The company may change your reporting line as the business grows or teams are reorganised. If that happens, you will be told before the change takes effect.

You will also have access to HR Centre, our people system, from your first day. There you can see your leave balance, ask for leave, claim expenses, ask for letters, read and sign our policies, follow your training and see your attendance. Most requests you make there go straight to your manager for approval, and you can follow each one until it is decided.

Place of work

Your normal place of work will be our office at [office address and city]. Because our work follows our customers, you may be asked to work for short periods at a customer's premises or another of our offices, in your home country or abroad. Where travel is needed, the company will arrange it and pay the reasonable costs, as explained under Business travel and expenses below.

A permanent move to another city or country will only take place with your agreement, and the terms of any such move will be set out in writing before it happens.

Start date

Your employment will start on {start_date}, or on another date that we agree in writing. Your first day will begin with an introduction to the company, your team and our systems. Please bring the original documents listed under Documents and checks below, so that we can complete your employee file and, where needed, your visa and work permit.

If you need to change your start date, please tell us as early as you can. We will do our best to agree a new date, but if the conditions of this offer are not met within a reasonable time, the company may withdraw the offer.

Conditions of this offer

This offer is conditional on each of the following:

1. The approval of your visa, work permit and residency, where these are needed for you to work for us.
2. Satisfactory references from at least two previous employers, or from other referees we accept.
3. Satisfactory checks of your identity, your right to work, your qualifications and, where the role requires it, your background.
4. A satisfactory medical examination, where this is required by law for your visa or work permit.
5. Your confirmation that you are not bound by any agreement with a previous employer that would prevent you from doing this job, or from doing it fully.
6. [Any other condition, or remove this line].

If any of these conditions is not met, or if any information you gave us during the selection process turns out to be untrue or incomplete in a way that matters, the company may withdraw this offer or, if you have already started, end your employment.

Your salary

Your total monthly salary will be {currency} {gross}, made up as follows:

Basic salary: {currency} {basic} a month.
Housing allowance: {currency} {housing} a month.
Transport allowance: {currency} {transport} a month.
Other allowances: {currency} {other} a month.

Your basic salary is the figure used to work out the benefits that the law links to it, such as end-of-service benefits and some kinds of paid leave. Allowances are paid for as long as you are entitled to them under your contract and our policies.

How you are paid

Your salary is paid monthly in arrears, into a bank account in your own name, through the wage protection system or other payment system that applies in the country where you work. Salaries are normally paid by the [day of the month] of the following month. For any month in which you join or leave, you are paid for the days you are employed.

You will receive a payslip for each month, which you can also see in HR Centre. Please check it and tell HR straight away if you think anything is wrong. Any amount paid to you by mistake must be repaid, and the company may recover it from later salary payments where the law allows.

Salary reviews, bonuses and incentives

Salaries are normally reviewed once a year, taking into account your performance, your grade, the company's results and the market. A review does not always lead to an increase, and any change will be confirmed to you in writing.

You may be eligible to take part in a bonus, commission or incentive scheme that applies to your role. [Describe the scheme that applies to the role, or write that no scheme applies]. The rules of any such scheme are set by the company, may change from year to year, and are explained in writing. Unless the rules of a scheme say otherwise, a payment under it is made at the company's discretion and is not part of your salary.

Working hours

Our normal working week is [number] days, from [first working day] to [last working day]. Normal office hours are [start time] to [end time], including a break for rest and meals. Your manager may agree different hours with you where the needs of the business or your role call for it, for example in operations teams that follow vessel and flight schedules.

During the holy month of Ramadan, and at any other time when the law requires it, working hours are reduced in line with the law and with the hours the company announces.

Our offices record attendance through the door access system. Your attendance is shown to you in HR Centre, and you will be asked to explain any day that the system records as missing or late. Please read the attendance policy so that you know how lateness, missed punches and working from another site are handled.

Overtime

Your role may sometimes require you to work beyond your normal hours, for example to meet a deadline, handle an urgent matter or support a customer in another time zone. Where the law entitles you to be paid for overtime, or to take time off in its place, the company will do so in line with the law and with the overtime policy. Overtime must be agreed with your manager in advance, except in a genuine emergency.

If you work on a weekend or a public holiday at your manager's request, you may ask for compensatory time off, which is shown in HR Centre as comp off. Comp off must be approved by your manager and taken within the period our policy sets.

Probation

The first {probation_months} months of your employment are a probation period. During probation, you and your manager will meet regularly to talk about how you are settling in, what is going well and where you need more support. Towards the end of the period, your manager will review your performance with you and confirm whether your employment continues.

The company may extend your probation where the law allows, for example if you have been absent for a long time or more time is needed to assess your performance. You will be told in writing before any extension.

During probation, either side may end the employment by giving the notice that the law requires for the probation period. If you leave during probation to join another employer in the same country, the law may require you to give longer notice, and the new employer or you may have to compensate the company for the costs of your recruitment. Please ask HR if you would like to know exactly what applies to you.

Annual leave

You are entitled to [number] working days of paid annual leave for each full year of service, which builds up month by month as you work. In your first year, leave can normally be taken once you have completed your probation, unless your manager agrees otherwise. Your balance is always shown in HR Centre.

Leave must be asked for in HR Centre and approved by your manager before you take it. We ask you to plan your leave early, to tell your manager about long breaks well in advance, and to make sure your work is covered while you are away. Busy periods in the shipping calendar may limit how much leave can be taken at once.

Leave not taken by the end of the year may be carried forward or paid out only as the leave policy and the law allow. When your employment ends, you will be paid for any leave you have earned but not taken, and any leave taken beyond what you have earned will be deducted from your final pay where the law allows.

Public holidays

You are entitled to the paid public holidays announced by the government of the country where you work. The company publishes the holiday calendar in HR Centre. If you are asked to work on a public holiday, you will be paid for it or given time off in its place, in line with the law.

Sick leave

If you are ill and cannot work, please tell your manager as early as possible on the first day, and record the absence in HR Centre. For an absence of more than [number] days, or whenever the company asks for one, you must provide a medical certificate from a licensed doctor, which you can upload in HR Centre.

Sick leave is paid in line with the law of the country where you work, which may provide for periods on full pay, half pay and no pay. Sick leave is not available during probation where the law says so, and it is not paid when the illness results from misconduct.

Other leave

You may also be entitled to other kinds of leave, as the law and our policies allow. These include maternity and parental leave, leave on the death of a close family member, leave for study or examinations, leave for religious pilgrimage, and unpaid leave in special circumstances. The leave policy explains each kind, who may take it, how long it lasts and how it is paid. All leave is asked for and approved in HR Centre.

Medical insurance

The company will provide you with medical insurance at the level that applies to your grade, from the date your employment starts or, where the insurer requires it, from the date your visa is issued. [State whether family members are covered, and on what terms, or remove this line]. Details of the cover, the network of clinics and hospitals and how to make a claim will be given to you when you join.

Visa, work permit and residency

Where you need a visa, work permit or residency to work for us, the company will apply for them and pay the costs that the law places on the employer. You must give us the documents we ask for promptly, attend any appointments, and keep your passport valid for the whole of your employment.

The company does not keep your passport. It is your own document and you keep it, except for the short time it may be needed for a government process.

Travel home

[If the role includes a ticket home, describe it here, for example one economy return ticket to your home country for each completed year of service. Otherwise remove this paragraph.]

End-of-service benefits

When your employment ends, you will be entitled to the end-of-service gratuity or other benefits that the law of the country where you work provides, worked out on your last basic salary and your length of continuous service. If the company takes part in an approved savings or pension scheme in place of the gratuity, you will be told how it works when you join.

Business travel and expenses

The company will pay the reasonable costs you incur while working for us, such as approved business travel, accommodation, meals while travelling and customer entertainment, provided they are agreed in advance where the policy requires it and are claimed in line with the travel and expenses policy.

Expenses are claimed in HR Centre, with a receipt or invoice for each cost. Claims are approved by your manager, checked by HR and finance, and paid with your salary or by bank transfer. Please make claims promptly. Costs that are not supported by receipts, or that fall outside the policy, may not be paid back.

Equipment and systems

The company will give you the equipment and access you need to do your job, which may include a laptop, a mobile phone, a company email address and access to our business systems. This equipment and these accounts belong to the company and are given to you for work.

You must take reasonable care of company equipment, keep your passwords secret, use multi-factor sign-in where it is offered, and report a lost or stolen device straight away. The company may check how its systems and equipment are used, in line with the law and our policies, to keep our customers' data and our business safe. Please do not use company systems to store personal files you would not want others to see.

Confidentiality

In your work you will see information that is valuable to the company and to our customers: prices and contracts, supplier agreements, customer lists, margins, plans and the personal data of colleagues and customers. All of this is confidential.

You must not share confidential information with anyone outside the company, or with colleagues who do not need it for their work, and you must not use it for any purpose other than your job. This duty applies during your employment and continues after it ends, for as long as the information remains confidential. It does not stop you from reporting a genuine concern to a regulator or other authority, or from doing anything the law requires.

Personal data

The company keeps personal information about you in order to employ you, pay you, meet its legal duties and run the business. This includes your contact details, identity documents, bank details, pay, attendance, leave, performance and, where needed, health information. The privacy notice for employees, which you will receive when you join, explains what we keep, why, who can see it, how long it is kept and how to ask about it. You can see and correct much of this information yourself in HR Centre.

You must also handle the personal data of customers and colleagues with care, only for the purpose it was collected for, and in line with our data protection policy.

Work you create

Anything you create in the course of your employment, including documents, reports, rate sheets, software, designs, presentations, processes and ideas for improving our services, belongs to the company. Where the law requires it, you agree to sign any document needed to confirm the company's ownership. This does not apply to work you create entirely in your own time, without using company equipment or information, and that has nothing to do with our business.

Other work and conflicts of interest

Your job with us is expected to be your main occupation. Before you take on any other paid work, directorship or business interest, please ask your manager and HR in writing, so that we can check it does not conflict with your role or with our business. You must not work for, or hold an interest in, a competitor, customer or supplier of the company without written approval.

If you, a family member or a close friend has an interest that could affect, or appear to affect, the decisions you make for the company, you must declare it straight away. Declaring a conflict is never held against you. Hiding one may be.

Gifts and fair business

We win and keep business on the quality of our service and the fairness of our prices. You must never offer, give, ask for or accept a bribe, a facilitation payment or any other improper advantage, whether directly or through someone else. Small gifts and modest hospitality are acceptable only within the limits of our gifts and hospitality policy, and must be declared where the policy says so.

Our industry is closely regulated. You must follow the laws, licences, sanctions and security rules that apply to your work, and you must never help anyone to hide the true nature of a transaction. If you are unsure whether something is allowed, stop and ask your manager or the compliance team before you act. You will never be criticised for asking.

Policies and conduct

You agree to follow the company's policies, which are published in HR Centre and which you will be asked to read and sign when you join and whenever they change. They cover, among other things, conduct at work, attendance, leave, travel and expenses, information security, data protection, anti-bribery, health and safety, and how to raise a concern or a grievance.

We expect everyone to treat colleagues, customers and suppliers with respect. Harassment, bullying and discrimination of any kind are not tolerated. If you experience or see behaviour that worries you, please raise it with your manager, HR or a senior manager you trust. Concerns can also be raised in HR Centre. Nobody will be treated unfairly for raising a genuine concern.

A breach of the law or of our policies may lead to disciplinary action, which may include a written warning, a deduction or suspension where the law allows, or dismissal. Before any disciplinary decision, you will be told what is alleged and given the chance to respond, in line with the disciplinary procedure and the law.

Health and safety

The company is responsible for providing a safe place to work. You are responsible for working safely, following the safety rules of the sites you visit, including warehouses, ports and airports, using any protective equipment provided, and reporting accidents, near misses and hazards straight away.

Learning and development

We want you to keep learning. During the year, you and your manager will agree goals, review your progress and talk about the skills you want to build. Courses assigned to you, including compulsory training on compliance, information security and safety, are shown in HR Centre and must be completed by their due date.

Where the company pays for a course, qualification or certification that goes beyond your everyday training, you may be asked to agree in writing to repay some or all of the cost if you leave within a set period after completing it, where the law allows.

Ending the employment

After probation, either you or the company may end your employment by giving {notice} of notice in writing, or the longer period that the law requires. The company may choose to pay you your salary for the notice period in place of some or all of the notice, or ask you not to come to work during it while still being paid.

The company may end your employment without notice where the law allows this, for example in cases of serious misconduct. Your employment will also end automatically if your right to work in the country ends and cannot be renewed.

Before you leave, you will be asked to complete the exit checklist in HR Centre, hand over your work, return company property and settle any amounts you owe. Your final pay, including any leave you have earned but not taken and your end-of-service benefits, will be paid within the time the law sets. You may ask for an experience certificate, which the company will provide.

After you leave

For [number] months after your employment ends, you agree not to approach or deal with any customer or supplier that you dealt with in your last [number] months with us, for the purpose of taking their business away from the company, and not to encourage any employee of the company to leave. These restrictions are limited to what is reasonable to protect the company's business and apply only as far as the law of the country where you work allows. [Remove this paragraph if no restriction is to apply].

Returning company property

When your employment ends, or at any earlier time the company asks, you must return all company property in your possession, including equipment, access cards, documents and files, and delete any company information held on personal devices, confirming in writing that you have done so.

Deductions

Where the law allows, the company may deduct from your salary or final pay any amount you owe to the company, such as an advance or loan not yet repaid, an overpayment, the cost of company property you have not returned, or an amount ordered by a court or authority. Deductions are made only within the limits and in the way that the law sets, and you will be told about them in advance.

Documents and checks

Please bring the following originals to your first day, together with a copy of each:

1. Your passport, with at least six months of validity remaining.
2. Your national identity card or residency card, if you already have one.
3. Your highest educational certificates and, where required, their attestation.
4. Experience certificates or letters from your previous employers.
5. Recent passport-size photographs with a white background.
6. Your bank account details, in your own name.
7. [Any other document required for this role or country, or remove this line].

You must tell HR promptly if any of your personal details change, such as your address, marital status, emergency contact or the expiry dates of your documents. Most of these can be updated in HR Centre.

The terms of your employment

This letter, together with the employment contract issued under the labour law of the country where you work and the company's policies as they apply from time to time, sets out the terms of your employment. If this letter and the official contract differ, the official contract applies to the extent the law requires, and the company will make sure that the two are brought into line.

The company may change its policies from time to time, and you will be told of any change that affects you. Changes to your own terms, such as your pay, role or place of work, will only be made in writing and in line with the law.

This offer is governed by the law of the country where you will work, and any dispute about it will be dealt with by the competent authorities and courts of that country.

Accepting this offer

This offer remains open until [the date by which the candidate must accept]. To accept it, please sign and date the acceptance below and return a copy to us, either by email or in person. If we do not hear from you by then, we will take it that you do not wish to accept.

Please treat this offer, and the salary and benefits in it, as confidential.

We are very much looking forward to welcoming you to {company}. If you have any questions about this letter, your first day or anything else, please do not hesitate to contact us. We will be glad to help.

Yours sincerely,
LETTER;

    /** The standard letter HR starts from. */
    public static function standard(): string
    {
        return self::TEXT;
    }
}
